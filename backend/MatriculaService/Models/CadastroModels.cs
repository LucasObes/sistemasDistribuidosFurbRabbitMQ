namespace MatriculaService.Models;

// Contratos de escrita do catálogo e da situação acadêmica, usados pelo script de carga
// (scripts/carga) com os dados de dados/academico.yml. Os campos são anuláveis: quem
// valida é o CadastroAcademico, que devolve uma mensagem clara em vez do erro padrão.

/// <summary>Corpo de <c>PUT /api/disciplinas/{codigo}</c>.</summary>
public sealed record DisciplinaRequest(
    string? Nome,
    int? Creditos,
    string? Area,
    IReadOnlyList<string>? PreRequisitos);

/// <summary>
/// Corpo de <c>PUT /api/turmas/{disciplina}/{turma}</c>. Horários no formato <c>HH:mm</c>.
/// <see cref="Ocupadas"/> só vale na criação: depois, quem mexe nas vagas são as matrículas.
/// </summary>
public sealed record TurmaRequest(
    string? Semestre,
    DayOfWeek? DiaSemana,
    string? HoraInicio,
    string? HoraFim,
    int? Vagas,
    int? Ocupadas);

/// <summary>
/// Corpo de <c>PUT /api/alunos/{matricula}</c>. Nome e curso não vêm aqui: são do
/// Serviço de Usuários, consultado quando o aluno ainda não existe neste serviço.
/// </summary>
public sealed record AlunoRequest(bool? PendenciaFinanceira, IReadOnlyList<string>? Historico);

/// <summary>Situação acadêmica do aluno: o que as regras de matrícula enxergam.</summary>
public sealed record AlunoAcademico(
    string Matricula,
    string Nome,
    string Curso,
    bool PendenciaFinanceira,
    IReadOnlyList<string> Historico);

/// <summary>Erro com mensagem para quem chamou a API.</summary>
public sealed record Erro(string Mensagem);
