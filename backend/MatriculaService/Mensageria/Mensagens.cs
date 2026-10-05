using System.Text.Json;
using System.Text.Json.Serialization;

namespace MatriculaService.Mensageria;

// Contratos da seção 2.3 do documento do trabalho.

/// <summary>Mensagem <c>matricula.solicitada</c>, publicada pelo Portal.</summary>
public sealed record MatriculaSolicitada(
    string Protocolo,
    string Semestre,
    AlunoSolicitante Aluno,
    IReadOnlyList<DisciplinaSolicitada> Disciplinas,
    DateTimeOffset SolicitadoEm);

public sealed record AlunoSolicitante(string Matricula, string? Curso = null);

public sealed record DisciplinaSolicitada(string Codigo, string Turma);

/// <summary>
/// Mensagens <c>matricula.efetivada</c> e <c>matricula.rejeitada</c>: mesmo formato,
/// o que muda é a routing key. Rejeitada = nenhuma disciplina pôde ser efetivada.
/// </summary>
public sealed record MatriculaResultado(
    string Protocolo,
    string Semestre,
    AlunoResultado Aluno,
    IReadOnlyList<DisciplinaSolicitada> DisciplinasEfetivadas,
    IReadOnlyList<DisciplinaRecusada> DisciplinasRecusadas,
    DateTimeOffset EfetivadoEm)
{
    [JsonIgnore]
    public string RoutingKey =>
        DisciplinasEfetivadas.Count > 0 ? Topologia.RoutingKeyEfetivada : Topologia.RoutingKeyRejeitada;
}

public sealed record AlunoResultado(string Matricula);

public sealed record DisciplinaRecusada(string Codigo, string Turma, MotivoRecusa Motivo);

/// <summary>Serializado em maiúsculas com underscore: SEM_VAGA, PRE_REQUISITO_PENDENTE, ...</summary>
public enum MotivoRecusa
{
    SemVaga,
    PreRequisitoPendente,
    ChoqueHorario,
    DisciplinaRepetida,
    PendenciaFinanceira
}

public static class MensagemJson
{
    public static readonly JsonSerializerOptions Opcoes = new(JsonSerializerDefaults.Web)
    {
        // Sem isto, um campo obrigatório ausente no JSON viraria null silenciosamente
        // em vez de estourar e mandar a mensagem malformada para a DLQ.
        RespectNullableAnnotations = true,
        RespectRequiredConstructorParameters = true,
        Converters = { new JsonStringEnumConverter(JsonNamingPolicy.SnakeCaseUpper) }
    };
}