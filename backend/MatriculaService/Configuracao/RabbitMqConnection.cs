using Microsoft.Extensions.Options;
using RabbitMQ.Client;
using RabbitMQ.Client.Exceptions;

namespace MatriculaService.Configuracao;

/// <summary>
/// Conexão única da aplicação com o broker (abrir conexão é caro; canais é que são baratos).
/// Se o RabbitMQ ainda não estiver no ar, tenta de novo em vez de derrubar o serviço.
/// </summary>
public sealed class RabbitMqConnection(IOptions<RabbitMqOptions> options, ILogger<RabbitMqConnection> logger)
    : IAsyncDisposable
{
    private static readonly TimeSpan IntervaloNovaTentativa = TimeSpan.FromSeconds(5);

    private readonly SemaphoreSlim _lock = new(1, 1);
    private IConnection? _conexao;

    public async Task<IConnection> ObterAsync(CancellationToken ct)
    {
        if (_conexao is { IsOpen: true }) return _conexao;

        await _lock.WaitAsync(ct);
        try
        {
            if (_conexao is { IsOpen: true }) return _conexao;

            var opt = options.Value;
            var factory = new ConnectionFactory
            {
                HostName = opt.Host,
                Port = opt.Port,
                VirtualHost = opt.VirtualHost,
                UserName = opt.User,
                Password = opt.Password,
                AutomaticRecoveryEnabled = true,
                // Uma mensagem por vez dentro da instância: as regras de vaga rodam
                // em série, sem duas threads disputando a mesma turma.
                ConsumerDispatchConcurrency = 1,
                ClientProvidedName = "servico-academico"
            };

            while (true)
            {
                try
                {
                    _conexao = await factory.CreateConnectionAsync(ct);
                    logger.LogInformation(
                        "Conectado ao RabbitMQ em {Host}:{Porta}, vhost {Vhost}, usuário {Usuario}",
                        opt.Host, opt.Port, opt.VirtualHost, opt.User);
                    return _conexao;
                }
                catch (BrokerUnreachableException ex)
                {
                    logger.LogWarning(
                        "RabbitMQ indisponível ({Erro}). Nova tentativa em {Segundos}s",
                        ex.InnerException?.Message ?? ex.Message, IntervaloNovaTentativa.TotalSeconds);
                    await Task.Delay(IntervaloNovaTentativa, ct);
                }
            }
        }
        finally
        {
            _lock.Release();
        }
    }

    public async ValueTask DisposeAsync()
    {
        if (_conexao is not null)
        {
            if (_conexao.IsOpen) await _conexao.CloseAsync();
            await _conexao.DisposeAsync();
        }
        _lock.Dispose();
    }
}