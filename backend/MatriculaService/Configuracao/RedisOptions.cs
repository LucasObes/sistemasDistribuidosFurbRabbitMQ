using Microsoft.Extensions.Configuration;
using StackExchange.Redis;

namespace MatriculaService.Configuracao;

/// <summary>
/// Conexão com o Redis que guarda a cópia de leitura do catálogo (disciplinas, turmas e vagas).
/// Lida das variáveis de ambiente, como as do RabbitMQ.
/// </summary>
public sealed class RedisOptions
{
    [ConfigurationKeyName("REDIS_HOST")]
    public string Host { get; set; } = "localhost";

    [ConfigurationKeyName("REDIS_PORT")]
    public int Port { get; set; } = 6379;

    [ConfigurationKeyName("REDIS_PASSWORD")]
    public string Password { get; set; } = "";

    [ConfigurationKeyName("REDIS_DATABASE")]
    public int Database { get; set; }

    /// <summary>Limite de tempo que o cache pode ficar defasado se uma atualização se perder.</summary>
    [ConfigurationKeyName("REDIS_CACHE_TTL_SEGUNDOS")]
    public int TtlSegundos { get; set; } = 600;

    public ConfigurationOptions ParaStackExchange()
    {
        var opcoes = new ConfigurationOptions
        {
            EndPoints = { { Host, Port } },
            DefaultDatabase = Database,
            ClientName = "servico-academico",
            // Sobe mesmo com o Redis fora do ar e reconecta sozinho; enquanto isso a
            // API lê direto do SQLite.
            AbortOnConnectFail = false,
            ConnectTimeout = 3000,
            SyncTimeout = 2000,
            AsyncTimeout = 2000
        };

        if (!string.IsNullOrEmpty(Password)) opcoes.Password = Password;

        return opcoes;
    }
}
