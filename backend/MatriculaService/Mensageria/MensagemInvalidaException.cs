namespace MatriculaService.Mensageria;

/// <summary>
/// Erro permanente: repetir a mensagem não vai adiantar (JSON malformado, aluno inexistente,
/// semestre fora do formato). A mensagem é rejeitada sem requeue e o broker a manda para a
/// <c>matricula.dlx</c>, de onde cai na <c>matricula.dlq</c> para análise da secretaria.
/// </summary>
public sealed class MensagemInvalidaException(string mensagem, Exception? inner = null)
    : Exception(mensagem, inner);