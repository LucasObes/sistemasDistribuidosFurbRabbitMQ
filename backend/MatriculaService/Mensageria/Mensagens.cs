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

public sealed record AlunoSolicitante(string Matricula, string? Curso = null, string? Email = null);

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

/// <summary>
/// O e-mail vem da solicitação do Portal e é repassado no resultado: sem ele o Serviço
/// de Notificação cai no destinatário padrão e manda tudo para o mesmo endereço.
/// </summary>
public sealed record AlunoResultado(string Matricula, string? Email = null);

public sealed record DisciplinaRecusada(string Codigo, string Turma, MotivoRecusa Motivo);

/// <summary>Serializado em maiúsculas com underscore: SEM_VAGA, PRE_REQUISITO_PENDENTE, ...</summary>
public enum MotivoRecusa
{
    SemVaga,
    PreRequisitoPendente,
    ChoqueHorario,
    DisciplinaRepetida,
    PendenciaFinanceira,

    /// <summary>A disciplina ou a turma pedida não existe no catálogo do semestre.</summary>
    TurmaInexistente
}

/// <summary>
/// Escreve a data no formato do documento (2026-09-23T19:04:13-03:00), sem fração de
/// segundo. O consumidor do Portal valida o campo com regex e recusa a casa decimal
/// que o serializador padrão do .NET gera.
/// </summary>
public sealed class DataHoraOffsetConverter : JsonConverter<DateTimeOffset>
{
    private const string Formato = "yyyy-MM-ddTHH:mm:sszzz";

    public override DateTimeOffset Read(ref Utf8JsonReader reader, Type tipo, JsonSerializerOptions opcoes) =>
        reader.GetDateTimeOffset();

    public override void Write(Utf8JsonWriter writer, DateTimeOffset valor, JsonSerializerOptions opcoes) =>
        writer.WriteStringValue(valor.ToString(Formato, System.Globalization.CultureInfo.InvariantCulture));
}

public static class MensagemJson
{
    public static readonly JsonSerializerOptions Opcoes = new(JsonSerializerDefaults.Web)
    {
        // Sem isto, um campo obrigatório ausente no JSON viraria null silenciosamente
        // em vez de estourar e mandar a mensagem malformada para a DLQ.
        RespectNullableAnnotations = true,
        RespectRequiredConstructorParameters = true,
        Converters =
        {
            new JsonStringEnumConverter(JsonNamingPolicy.SnakeCaseUpper),
            new DataHoraOffsetConverter()
        }
    };
}