using System.Text.Json;
using MatriculaService.Configuracao;
using MatriculaService.Dados;
using MatriculaService.Mensageria;
using Microsoft.EntityFrameworkCore;
using Microsoft.Extensions.Options;

namespace MatriculaService.Dominio;

public sealed record ResultadoProcessamento(MatriculaResultado Resultado, bool JaProcessado);

/// <summary>
/// Regras de matrícula (seção 1.1): pendência financeira, pré-requisito, choque de
/// horário e vaga na turma. Grava o resultado e o protocolo na mesma transação lógica.
/// </summary>
public sealed class ProcessadorMatricula(
    AcademicoDbContext db,
    IOptions<AcademicoOptions> options,
    ILogger<ProcessadorMatricula> logger)
{
    public async Task<ResultadoProcessamento> ProcessarAsync(MatriculaSolicitada msg, CancellationToken ct)
    {
        Validar(msg);

        // Idempotência: o mesmo protocolo pode chegar duas vezes se o serviço cair
        // depois de gravar a matrícula e antes de confirmar a mensagem.
        var processado = await db.ProtocolosProcessados
            .AsNoTracking()
            .FirstOrDefaultAsync(p => p.Protocolo == msg.Protocolo, ct);

        if (processado is not null)
        {
            var anterior = JsonSerializer.Deserialize<MatriculaResultado>(
                processado.ResultadoJson, MensagemJson.Opcoes)!;
            return new ResultadoProcessamento(anterior, JaProcessado: true);
        }

        var aluno = await db.Alunos
            .Include(a => a.Historico)
            .FirstOrDefaultAsync(a => a.Matricula == msg.Aluno.Matricula, ct);

        if (aluno is null)
        {
            // Aluno inexistente não se resolve com nova tentativa: vai para a DLQ.
            throw new MensagemInvalidaException(
                $"Aluno {msg.Aluno.Matricula} não encontrado (protocolo {msg.Protocolo})");
        }

        var efetivadas = new List<DisciplinaSolicitada>();
        var recusadas = new List<DisciplinaRecusada>();

        if (aluno.PendenciaFinanceira)
        {
            recusadas.AddRange(msg.Disciplinas.Select(d =>
                new DisciplinaRecusada(d.Codigo, d.Turma, MotivoRecusa.PendenciaFinanceira)));

            return await GravarAsync(msg, efetivadas, recusadas, ct);
        }

        var concluidas = aluno.Historico.Select(h => h.DisciplinaCodigo).ToHashSet();

        // Horários já ocupados pelo aluno neste semestre (matrículas anteriores)
        var grade = await db.Matriculas
            .Where(m => m.AlunoMatricula == aluno.Matricula && m.Semestre == msg.Semestre)
            .Select(m => m.Turma!)
            .ToListAsync(ct);

        foreach (var pedida in msg.Disciplinas)
        {
            var turma = await ObterOuCriarTurmaAsync(pedida, msg.Semestre, ct);

            if (grade.Any(t => t.DisciplinaCodigo == pedida.Codigo))
            {
                recusadas.Add(new DisciplinaRecusada(pedida.Codigo, pedida.Turma, MotivoRecusa.DisciplinaRepetida));
                continue;
            }

            var preRequisitos = await db.PreRequisitos
                .Where(p => p.DisciplinaCodigo == pedida.Codigo)
                .Select(p => p.RequisitoCodigo)
                .ToListAsync(ct);

            if (preRequisitos.Any(r => !concluidas.Contains(r)))
            {
                recusadas.Add(new DisciplinaRecusada(pedida.Codigo, pedida.Turma, MotivoRecusa.PreRequisitoPendente));
                continue;
            }

            if (grade.Any(t => t.ChocaCom(turma)))
            {
                recusadas.Add(new DisciplinaRecusada(pedida.Codigo, pedida.Turma, MotivoRecusa.ChoqueHorario));
                continue;
            }

            if (!turma.TemVaga)
            {
                recusadas.Add(new DisciplinaRecusada(pedida.Codigo, pedida.Turma, MotivoRecusa.SemVaga));
                continue;
            }

            turma.Ocupadas++;
            grade.Add(turma);
            efetivadas.Add(pedida);

            db.Matriculas.Add(new MatriculaRealizada
            {
                Protocolo = msg.Protocolo,
                AlunoMatricula = aluno.Matricula,
                Semestre = msg.Semestre,
                // Navegação em vez de TurmaId: a turma recém-criada ainda não tem Id gerado
                Turma = turma,
                EfetivadaEm = DateTimeOffset.Now
            });
        }

        return await GravarAsync(msg, efetivadas, recusadas, ct);
    }

    /// <summary>
    /// A disciplina é dado do Portal, não do catálogo local: o que não existe é criado
    /// em vez de recusado. A turma nova entra sem horário (a mensagem não informa) e com
    /// a capacidade padrão, então ela não participa da regra de choque de horário.
    /// </summary>
    private async Task<Turma> ObterOuCriarTurmaAsync(
        DisciplinaSolicitada pedida, string semestre, CancellationToken ct)
    {
        var turma = await db.Turmas.FirstOrDefaultAsync(
            t => t.DisciplinaCodigo == pedida.Codigo
                 && t.Codigo == pedida.Turma
                 && t.Semestre == semestre,
            ct);

        if (turma is not null) return turma;

        var disciplina = await db.Disciplinas.FirstOrDefaultAsync(d => d.Codigo == pedida.Codigo, ct);

        if (disciplina is null)
        {
            disciplina = new Disciplina
            {
                Codigo = pedida.Codigo,
                Nome = pedida.Codigo, // nome oficial não vem na mensagem
                CriadaPelaSolicitacao = true
            };
            db.Disciplinas.Add(disciplina);

            logger.LogInformation("Disciplina {Codigo} criada a partir da solicitação", pedida.Codigo);
        }

        turma = new Turma
        {
            DisciplinaCodigo = pedida.Codigo,
            Codigo = pedida.Turma,
            Semestre = semestre,
            Vagas = options.Value.VagasPadrao,
            Ocupadas = 0,
            CriadaPelaSolicitacao = true
        };
        db.Turmas.Add(turma);

        logger.LogInformation(
            "Turma {Disciplina} {Turma} de {Semestre} criada a partir da solicitação com {Vagas} vagas",
            pedida.Codigo, pedida.Turma, semestre, turma.Vagas);

        return turma;
    }

    private async Task<ResultadoProcessamento> GravarAsync(
        MatriculaSolicitada msg,
        List<DisciplinaSolicitada> efetivadas,
        List<DisciplinaRecusada> recusadas,
        CancellationToken ct)
    {
        var resultado = new MatriculaResultado(
            msg.Protocolo,
            msg.Semestre,
            new AlunoResultado(msg.Aluno.Matricula),
            efetivadas,
            recusadas,
            DateTimeOffset.Now);

        db.ProtocolosProcessados.Add(new ProtocoloProcessado
        {
            Protocolo = msg.Protocolo,
            ResultadoJson = JsonSerializer.Serialize(resultado, MensagemJson.Opcoes),
            RoutingKey = resultado.RoutingKey,
            ProcessadoEm = DateTimeOffset.Now
        });

        await db.SaveChangesAsync(ct);

        logger.LogInformation(
            "Protocolo {Protocolo}: {Efetivadas} efetivada(s), {Recusadas} recusada(s)",
            msg.Protocolo, efetivadas.Count, recusadas.Count);

        return new ResultadoProcessamento(resultado, JaProcessado: false);
    }

    private static void Validar(MatriculaSolicitada msg)
    {
        if (string.IsNullOrWhiteSpace(msg.Protocolo))
            throw new MensagemInvalidaException("Mensagem sem protocolo");

        if (string.IsNullOrWhiteSpace(msg.Semestre))
            throw new MensagemInvalidaException($"Protocolo {msg.Protocolo} sem semestre");

        if (string.IsNullOrWhiteSpace(msg.Aluno.Matricula))
            throw new MensagemInvalidaException($"Protocolo {msg.Protocolo} sem matrícula do aluno");

        if (msg.Disciplinas.Count == 0)
            throw new MensagemInvalidaException($"Protocolo {msg.Protocolo} sem disciplinas");

        foreach (var d in msg.Disciplinas)
        {
            if (string.IsNullOrWhiteSpace(d.Codigo) || string.IsNullOrWhiteSpace(d.Turma))
                throw new MensagemInvalidaException(
                    $"Protocolo {msg.Protocolo} com disciplina sem código ou turma");
        }
    }
}