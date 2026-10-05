namespace MatriculaService.Mensageria;

/// <summary>
/// Nomes definidos em <c>rabbitmq/definitions.json</c>. O serviço nunca declara exchange
/// nem fila: o broker já as cria e o usuário "academico" não tem permissão de configure.
/// </summary>
public static class Topologia
{
    public const string Exchange = "matricula.eventos";
    public const string FilaSolicitacoes = "matricula.solicitacoes";

    public const string RoutingKeyEfetivada = "matricula.efetivada";
    public const string RoutingKeyRejeitada = "matricula.rejeitada";
}