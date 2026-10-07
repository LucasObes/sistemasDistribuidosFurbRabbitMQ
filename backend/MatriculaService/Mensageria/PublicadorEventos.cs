using System.Text.Json;
using MatriculaService.Configuracao;
using RabbitMQ.Client;

namespace MatriculaService.Mensageria;

/// <summary>
/// Publica o resultado na exchange <c>matricula.eventos</c> com publisher confirms:
/// o await só volta depois que o broker confirma que gravou a mensagem.
/// </summary>
public sealed class PublicadorEventos(RabbitMqConnection conexao, ILogger<PublicadorEventos> logger)
    : IAsyncDisposable
{
    private readonly SemaphoreSlim _lock = new(1, 1);
    private IChannel? _canal;

    public async Task PublicarAsync(MatriculaResultado resultado, CancellationToken ct)
    {
        var corpo = JsonSerializer.SerializeToUtf8Bytes(resultado, MensagemJson.Opcoes);

        var propriedades = new BasicProperties
        {
            Persistent = true, // delivery_mode = 2
            ContentType = "application/json",
            MessageId = resultado.Protocolo, // deixa o consumidor detectar repetição
            Timestamp = new AmqpTimestamp(DateTimeOffset.Now.ToUnixTimeSeconds()),
            AppId = "servico-academico"
        };

        // O canal não é thread-safe: uma publicação por vez.
        await _lock.WaitAsync(ct);
        try
        {
            var canal = await ObterCanalAsync(ct);

            await canal.BasicPublishAsync(
                exchange: Topologia.Exchange,
                routingKey: resultado.RoutingKey,
                mandatory: true, // sem fila casando com a routing key, o broker devolve a mensagem
                basicProperties: propriedades,
                body: corpo,
                cancellationToken: ct);
        }
        finally
        {
            _lock.Release();
        }

        logger.LogInformation(
            "Publicado {RoutingKey} do protocolo {Protocolo}",
            resultado.RoutingKey, resultado.Protocolo);
    }

    private async Task<IChannel> ObterCanalAsync(CancellationToken ct)
    {
        if (_canal is { IsOpen: true }) return _canal;

        var conn = await conexao.ObterAsync(ct);

        _canal = await conn.CreateChannelAsync(
            new CreateChannelOptions(
                publisherConfirmationsEnabled: true,
                publisherConfirmationTrackingEnabled: true),
            ct);

        _canal.BasicReturnAsync += (_, ea) =>
        {
            logger.LogError(
                "Mensagem devolvida pelo broker: {Codigo} {Texto} (routing key {RoutingKey})",
                ea.ReplyCode, ea.ReplyText, ea.RoutingKey);
            return Task.CompletedTask;
        };

        return _canal;
    }

    public async ValueTask DisposeAsync()
    {
        if (_canal is not null)
        {
            if (_canal.IsOpen) await _canal.CloseAsync();
            await _canal.DisposeAsync();
        }
        _lock.Dispose();
    }
}