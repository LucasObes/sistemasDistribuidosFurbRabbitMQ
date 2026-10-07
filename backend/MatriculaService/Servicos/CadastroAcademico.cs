using System.Globalization;
using System.Text.RegularExpressions;
using MatriculaService.Dados;
using MatriculaService.Dominio;
using MatriculaService.Models;
using Microsoft.EntityFrameworkCore;

namespace MatriculaService.Servicos;

public enum StatusEscrita
{
    Criado,
    Atualizado,
    Invalido,
    NaoEncontrado,
    Indisponivel
}

/// <summary>Resultado de uma escrita. Fora do sucesso, <see cref="Mensagem"/> explica o motivo.</summary>
public sealed record ResultadoEscrita<T>(StatusEscrita Status, T? Valor = null, string? Mensagem = null)
    where T : class
{
    public static ResultadoEscrita<T> Salvo(bool criado, T valor) =>
        new(criado ? StatusEscrita.Criado : StatusEscrita.Atualizado, valor);

    public static ResultadoEscrita<T> Falha(StatusEscrita status, string mensagem) => new(status, Mensagem: mensagem);
}

/// <summary>
/// Cadastro do catálogo (disciplinas e turmas) e da situação acadêmica dos alunos. Toda
/// escrita é idempotente: o mesmo pedido repetido cria na primeira vez e depois só
/// atualiza, o que permite rodar a carga de <c>dados/academico.yml</c> a cada subida.
/// </summary>
public sealed partial class CadastroAcademico(
    AcademicoDbContext db,
    CatalogoAcademico catalogo,
    UsuariosClient usuarios,
    ILogger<CadastroAcademico> logger)
{
    private static readonly string[] FormatosHora = ["HH:mm", "H:mm"];

    [GeneratedRegex("^[A-Z0-9]{2,16}$")]
    private static partial Regex CodigoValido();

    [GeneratedRegex("^[A-Z0-9]{1,4}$")]
    private static partial Regex TurmaValida();

    [GeneratedRegex(@"^\d{4}/[12]$")]
    private static partial Regex SemestreValido();

    [GeneratedRegex(@"^\d{4,20}$")]
    private static partial Regex MatriculaValida();

    public async Task<ResultadoEscrita<DisciplinaCatalogo>> SalvarDisciplinaAsync(
        string codigo, DisciplinaRequest req, CancellationToken ct)
    {
        codigo = Normalizar(codigo);
        var nome = req.Nome?.Trim() ?? "";
        var area = req.Area?.Trim() ?? "";
        var requisitos = (req.PreRequisitos ?? []).Select(Normalizar).Where(r => r != codigo).Distinct().Order().ToList();

        if (!CodigoValido().IsMatch(codigo))
            return Invalido<DisciplinaCatalogo>($"Código de disciplina inválido: {codigo}. Use letras e números, como CCP0031.");

        if (nome.Length is 0 or > 120)
            return Invalido<DisciplinaCatalogo>($"Disciplina {codigo}: informe o nome (até 120 caracteres).");

        if (req.Creditos is not (>= 1 and <= 30))
            return Invalido<DisciplinaCatalogo>($"Disciplina {codigo}: créditos devem estar entre 1 e 30.");

        if (area.Length is 0 or > 60)
            return Invalido<DisciplinaCatalogo>($"Disciplina {codigo}: informe a área (até 60 caracteres).");

        if (requisitos.FirstOrDefault(r => !CodigoValido().IsMatch(r)) is { } requisitoInvalido)
            return Invalido<DisciplinaCatalogo>($"Disciplina {codigo}: pré-requisito inválido {requisitoInvalido}.");

        var disciplina = await db.Disciplinas
            .Include(d => d.PreRequisitos)
            .FirstOrDefaultAsync(d => d.Codigo == codigo, ct);
        var criada = disciplina is null;

        if (disciplina is null)
        {
            disciplina = new Disciplina { Codigo = codigo, Nome = nome, Area = area };
            db.Disciplinas.Add(disciplina);
        }

        disciplina.Nome = nome;
        disciplina.Area = area;
        disciplina.Creditos = req.Creditos.Value;

        // A lista enviada substitui a anterior. O pré-requisito pode citar uma disciplina
        // ainda não cadastrada: a regra só compara códigos com o histórico do aluno.
        db.PreRequisitos.RemoveRange(disciplina.PreRequisitos);
        disciplina.PreRequisitos = requisitos
            .Select(r => new PreRequisito { DisciplinaCodigo = codigo, RequisitoCodigo = r })
            .ToList();

        await db.SaveChangesAsync(ct);
        await catalogo.InvalidarAsync(ct);

        logger.LogInformation("Disciplina {Codigo} {Acao}", codigo, criada ? "criada" : "atualizada");

        return ResultadoEscrita<DisciplinaCatalogo>.Salvo(
            criada, new DisciplinaCatalogo(codigo, nome, disciplina.Creditos, area, requisitos));
    }

    public async Task<ResultadoEscrita<TurmaCatalogo>> SalvarTurmaAsync(
        string disciplinaCodigo, string codigo, TurmaRequest req, CancellationToken ct)
    {
        disciplinaCodigo = Normalizar(disciplinaCodigo);
        codigo = Normalizar(codigo);
        var semestre = req.Semestre?.Trim() ?? "";
        var rotulo = $"Turma {disciplinaCodigo} {codigo}";

        if (!CodigoValido().IsMatch(disciplinaCodigo) || !TurmaValida().IsMatch(codigo))
            return Invalido<TurmaCatalogo>($"{rotulo}: código inválido. Use, por exemplo, CCP0031 e A.");

        if (!SemestreValido().IsMatch(semestre))
            return Invalido<TurmaCatalogo>($"{rotulo}: informe o semestre no formato AAAA/1 ou AAAA/2.");

        if (req.Vagas is not (>= 1 and <= 1000))
            return Invalido<TurmaCatalogo>($"{rotulo}: vagas devem estar entre 1 e 1000.");

        if (req.Ocupadas is < 0 || req.Ocupadas > req.Vagas)
            return Invalido<TurmaCatalogo>($"{rotulo}: ocupadas deve estar entre 0 e o número de vagas.");

        var semHorario = req.DiaSemana is null && string.IsNullOrWhiteSpace(req.HoraInicio)
                                               && string.IsNullOrWhiteSpace(req.HoraFim);
        TimeOnly? inicio = null;
        TimeOnly? fim = null;

        if (!semHorario)
        {
            if (req.DiaSemana is null || !Hora(req.HoraInicio, out var horaInicio) || !Hora(req.HoraFim, out var horaFim))
                return Invalido<TurmaCatalogo>(
                    $"{rotulo}: informe dia da semana, início e fim (HH:mm) juntos, ou nenhum dos três.");

            if (horaInicio >= horaFim)
                return Invalido<TurmaCatalogo>($"{rotulo}: o início precisa ser antes do fim.");

            inicio = horaInicio;
            fim = horaFim;
        }

        if (!await db.Disciplinas.AnyAsync(d => d.Codigo == disciplinaCodigo, ct))
            return Falha<TurmaCatalogo>(
                StatusEscrita.NaoEncontrado, $"{rotulo}: a disciplina {disciplinaCodigo} não existe; cadastre-a antes.");

        var turma = await db.Turmas.FirstOrDefaultAsync(
            t => t.DisciplinaCodigo == disciplinaCodigo && t.Codigo == codigo && t.Semestre == semestre, ct);
        var criada = turma is null;

        if (turma is null)
        {
            turma = new Turma
            {
                DisciplinaCodigo = disciplinaCodigo,
                Codigo = codigo,
                Semestre = semestre,
                Ocupadas = req.Ocupadas ?? 0
            };
            db.Turmas.Add(turma);
        }

        turma.Vagas = req.Vagas.Value;
        turma.DiaSemana = req.DiaSemana;
        turma.HoraInicio = inicio;
        turma.HoraFim = fim;

        await db.SaveChangesAsync(ct);
        await catalogo.InvalidarAsync(ct);

        logger.LogInformation("{Rotulo} de {Semestre} {Acao}", rotulo, semestre, criada ? "criada" : "atualizada");

        var salva = await catalogo.TurmaAsync(disciplinaCodigo, codigo, semestre, ct)
                    ?? throw new InvalidOperationException($"{rotulo} gravada mas não encontrada no catálogo");

        return ResultadoEscrita<TurmaCatalogo>.Salvo(criada, salva);
    }

    public async Task<ResultadoEscrita<AlunoAcademico>> SalvarAlunoAsync(
        string matricula, AlunoRequest req, CancellationToken ct)
    {
        matricula = matricula.Trim();
        var historico = (req.Historico ?? []).Select(Normalizar).Distinct().Order().ToList();

        if (!MatriculaValida().IsMatch(matricula))
            return Invalido<AlunoAcademico>($"Matrícula inválida: {matricula}. Use só números.");

        if (historico.FirstOrDefault(h => !CodigoValido().IsMatch(h)) is { } codigoInvalido)
            return Invalido<AlunoAcademico>($"Aluno {matricula}: disciplina inválida no histórico: {codigoInvalido}.");

        var aluno = await db.Alunos.Include(a => a.Historico).FirstOrDefaultAsync(a => a.Matricula == matricula, ct);
        var criado = aluno is null;

        if (aluno is null)
        {
            // A identidade é do Serviço de Usuários; aqui nasce só o registro acadêmico.
            UsuarioCadastrado? usuario;

            try
            {
                usuario = await usuarios.BuscarAsync(matricula, ct);
            }
            catch (Exception ex) when (ex is HttpRequestException or TaskCanceledException)
            {
                return Falha<AlunoAcademico>(
                    StatusEscrita.Indisponivel, $"Serviço de Usuários indisponível ao buscar o aluno {matricula}.");
            }

            if (usuario is null)
                return Falha<AlunoAcademico>(
                    StatusEscrita.NaoEncontrado,
                    $"Aluno {matricula} não existe no Serviço de Usuários; carregue os usuários antes.");

            aluno = new Aluno { Matricula = usuario.Matricula, Nome = usuario.Nome, Curso = usuario.Curso };
            db.Alunos.Add(aluno);
        }

        aluno.PendenciaFinanceira = req.PendenciaFinanceira ?? false;
        db.Historicos.RemoveRange(aluno.Historico);
        aluno.Historico = historico
            .Select(h => new HistoricoAluno { AlunoMatricula = aluno.Matricula, DisciplinaCodigo = h })
            .ToList();

        await db.SaveChangesAsync(ct);

        logger.LogInformation("Situação acadêmica do aluno {Matricula} {Acao}", matricula, criado ? "criada" : "atualizada");

        return ResultadoEscrita<AlunoAcademico>.Salvo(criado, ParaModelo(aluno));
    }

    public async Task<AlunoAcademico?> BuscarAlunoAsync(string matricula, CancellationToken ct)
    {
        var aluno = await db.Alunos
            .AsNoTracking()
            .Include(a => a.Historico)
            .FirstOrDefaultAsync(a => a.Matricula == matricula, ct);

        return aluno is null ? null : ParaModelo(aluno);
    }

    private static AlunoAcademico ParaModelo(Aluno aluno) =>
        new(
            aluno.Matricula,
            aluno.Nome,
            aluno.Curso,
            aluno.PendenciaFinanceira,
            aluno.Historico.Select(h => h.DisciplinaCodigo).Order().ToList());

    private static string Normalizar(string codigo) => codigo.Trim().ToUpperInvariant();

    private static bool Hora(string? texto, out TimeOnly hora) =>
        TimeOnly.TryParseExact(
            texto?.Trim(), FormatosHora, CultureInfo.InvariantCulture, DateTimeStyles.None, out hora);

    private static ResultadoEscrita<T> Invalido<T>(string mensagem) where T : class =>
        ResultadoEscrita<T>.Falha(StatusEscrita.Invalido, mensagem);

    private static ResultadoEscrita<T> Falha<T>(StatusEscrita status, string mensagem) where T : class =>
        ResultadoEscrita<T>.Falha(status, mensagem);
}
