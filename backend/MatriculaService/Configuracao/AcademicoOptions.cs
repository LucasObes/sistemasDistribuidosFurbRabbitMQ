using Microsoft.Extensions.Configuration;

namespace MatriculaService.Configuracao;

public sealed class AcademicoOptions
{
    /// <summary>
    /// Vagas atribuídas a uma turma criada a partir de uma solicitação do Portal,
    /// já que a mensagem não informa a capacidade.
    /// </summary>
    [ConfigurationKeyName("TURMA_VAGAS_PADRAO")]
    public int VagasPadrao { get; set; } = 40;
}