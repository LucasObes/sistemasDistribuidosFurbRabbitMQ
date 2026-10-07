namespace MatriculaService.Models;

// Contratos da API do catálogo: o que o Portal recebe em GET /api/disciplinas e /api/turmas.

/// <summary>Disciplina como o Portal a enxerga.</summary>
public sealed record DisciplinaCatalogo(
    string Codigo,
    string Nome,
    int Creditos,
    string Area,
    IReadOnlyList<string> PreRequisitos);

/// <summary>Disciplina com as turmas abertas no semestre consultado.</summary>
public sealed record DisciplinaComTurmas(
    string Codigo,
    string Nome,
    int Creditos,
    string Area,
    IReadOnlyList<string> PreRequisitos,
    IReadOnlyList<TurmaCatalogo> Turmas);

/// <summary>
/// Turma de um semestre com os dados da disciplina. <see cref="Ocupadas"/> é o único
/// campo que muda a cada matrícula; no Redis ele vive num hash separado.
/// </summary>
public sealed record TurmaCatalogo(
    string Disciplina,
    string Nome,
    string Turma,
    string Semestre,
    int Creditos,
    string Area,
    IReadOnlyList<string> PreRequisitos,
    DayOfWeek? DiaSemana,
    string? HoraInicio,
    string? HoraFim,
    int Vagas,
    int Ocupadas)
{
    public int VagasDisponiveis => Math.Max(0, Vagas - Ocupadas);

    /// <summary>Identificador usado pelo Portal no formulário: <c>CCP0031:A</c>.</summary>
    public string Chave => ChaveDe(Disciplina, Turma);

    public static string ChaveDe(string disciplina, string turma) => $"{disciplina}:{turma}";
}
