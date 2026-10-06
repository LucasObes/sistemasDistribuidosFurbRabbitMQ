using System.Text.Json;
using MatriculaService.Catalogo;
using MatriculaService.Dados;
using MatriculaService.Mensageria;
using MatriculaService.Usuarios;
using Microsoft.EntityFrameworkCore;

namespace MatriculaService.Dominio;

public sealed record ResultadoProcessamento(MatriculaResultado Resultado, bool JaProcessado);

/// <summary>
/// Regras de matrícula (seção 1.1): pendência financeira, pré-requisito, choque de
/// horário e vaga na turma. Grava o resultado e o protocolo na mesma transação lógica.
/// </summary>
public sealed class ProcessadorMatricula(
    AcademicoDbContext db,
    CatalogoAcademico catalogo,
    UsuariosClient usuarios,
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
            .FirstOrDefaultAsync(a => a.Matricula == msg.Aluno.Matricula, ct)
            ?? await CriarAlunoAsync(msg, ct);

        var efetivadas = new List<DisciplinaSolicitada>();
        var recusadas = new List<DisciplinaRecusada>();
        var alteradas = new List<Turma>();

        if (aluno.PendenciaFinanceira)
        {
            recusadas.AddRange(msg.Disciplinas.Select(d =>
                new DisciplinaRecusada(d.Codigo, d.Turma, MotivoRecusa.PendenciaFinanceira)));

            return await GravarAsync(msg, efetivadas, recusadas, alteradas, ct);
        }

        var concluidas = aluno.Historico.Select(h => h.DisciplinaCodigo).ToHashSet();

        // Horários já ocupados pelo aluno neste semestre (matrículas anteriores)
        var grade = await db.Matriculas
            .Where(m => m.AlunoMatricula == aluno.Matricula && m.Semestre == msg.Semestre)
            .Select(m => m.Turma!)
            .ToListAsync(ct);

        foreach (var pedida in msg.Disciplinas)
        {
            // O catálogo é deste serviço: turma que não existe é recusada, não criada.
            var turma = await db.Turmas.FirstOrDefaultAsync(
                t => t.DisciplinaCodigo == pedida.Codigo
                     && t.Codigo == pedida.Turma
                     && t.Semestre == msg.Semestre,
                ct);

            if (turma is null)
            {
                recusadas.Add(new DisciplinaRecusada(pedida.Codigo, pedida.Turma, MotivoRecusa.TurmaInexistente));
                continue;
            }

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
            alteradas.Add(turma);
            efetivadas.Add(pedida);

            db.Matriculas.Add(new MatriculaRealizada
            {
                Protocolo = msg.Protocolo,
                AlunoMatricula = aluno.Matricula,
                Semestre = msg.Semestre,
                TurmaId = turma.Id,
                EfetivadaEm = DateTimeOffset.Now
            });
        }

        return await GravarAsync(msg, efetivadas, recusadas, alteradas, ct);
    }

    /// <summary>
    /// Primeira solicitação de um aluno cadastrado pelo portal: a identidade é do Serviço
    /// de Usuários, e aqui nasce só o registro acadêmico (sem histórico e sem pendência).
    /// Ele é gravado na mesma transação da matrícula.
    /// </summary>
    private async Task<Aluno> CriarAlunoAsync(MatriculaSolicitada msg, CancellationToken ct)
    {
        // HttpRequestException (serviço fora do ar) sobe como falha transitória: o
        // consumidor devolve a mensagem para a fila e o broker tenta de novo.
        var usuario = await usuarios.BuscarAsync(msg.Aluno.Matricula, ct)
            // Aluno inexistente não se resolve com nova tentativa: vai para a DLQ.
            ?? throw new MensagemInvalidaException(
                $"Aluno {msg.Aluno.Matricula} não encontrado (protocolo {msg.Protocolo})");

        var aluno = new Aluno { Matricula = usuario.Matricula, Nome = usuario.Nome, Curso = usuario.Curso };
        db.Alunos.Add(aluno);

        logger.LogInformation(
            "Aluno {Matricula} ({Usuario}) registrado a partir do Serviço de Usuários",
            usuario.Matricula, usuario.Usuario);

        return aluno;
    }

    private async Task<ResultadoProcessamento> GravarAsync(
        MatriculaSolicitada msg,
        List<DisciplinaSolicitada> efetivadas,
        List<DisciplinaRecusada> recusadas,
        List<Turma> alteradas,
        CancellationToken ct)
    {
        var resultado = new MatriculaResultado(
            msg.Protocolo,
            msg.Semestre,
            new AlunoResultado(msg.Aluno.Matricula, msg.Aluno.Email),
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

        // Só depois do commit: o Redis é cópia de leitura, a verdade das vagas é o SQLite.
        await catalogo.AtualizarVagasAsync(msg.Semestre, alteradas, ct);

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