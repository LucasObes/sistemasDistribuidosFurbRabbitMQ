using Microsoft.Extensions.Configuration;

namespace MatriculaService.Configuracao;

/// <summary>
/// Dados de conexão lidos das variáveis de ambiente definidas no README
/// (RABBITMQ_HOST, RABBITMQ_PORT, RABBITMQ_VHOST, RABBITMQ_USER, RABBITMQ_PASSWORD).
/// Os valores do appsettings.json servem apenas de padrão para rodar fora do Docker.
/// </summary>
public sealed class RabbitMqOptions
{
    [ConfigurationKeyName("RABBITMQ_HOST")]
    public string Host { get; set; } = "localhost";

    [ConfigurationKeyName("RABBITMQ_PORT")]
    public int Port { get; set; } = 5672;

    [ConfigurationKeyName("RABBITMQ_VHOST")]
    public string VirtualHost { get; set; } = "matricula";

    [ConfigurationKeyName("RABBITMQ_USER")]
    public string User { get; set; } = "academico";

    [ConfigurationKeyName("RABBITMQ_PASSWORD")]
    public string Password { get; set; } = "";

    /// <summary>Quantas mensagens o broker entrega sem ack a esta instância (nivela a carga entre instâncias).</summary>
    [ConfigurationKeyName("RABBITMQ_PREFETCH")]
    public ushort Prefetch { get; set; } = 10;
}