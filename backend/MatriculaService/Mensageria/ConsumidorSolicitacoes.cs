using System.Text.Json;
using MatriculaService.Configuracao;
using MatriculaService.Dominio;
using Microsoft.Extensions.Options;
using RabbitMQ.Client;
using RabbitMQ.Client.Events;

namespace MatriculaService.Mensageria;

/// <summary>
/// Consome a fila <c>matricula.solicitacoes</c>, aplica as regras e publica o resultado.
/// Ack manual: a mensagem só é confirmada depois de gravada no banco e publicada.
/// </summary>
public sealed class ConsumidorSolicitacoes(
    RabbitMqConnection conexao,
    PublicadorEventos publicador,
    IServiceScopeFactory escopos,
    IOptions<RabbitMqOptions> options,
    ILogger<ConsumidorSolicitacoes> logger) : BackgroundService
{
    private IChannel? _canal;

    protected override async Task ExecuteAsync(CancellationToken stoppingToken)
    {
        var conn = await conexao.ObterAsync(stoppingToken);
        _canal = await conn.CreateChannelAsync(cancellationToken: stoppingToken);

        // Limita as mensagens em processamento ao mesmo tempo, para que a carga
        // se divida de forma equilibrada entre as instâncias do serviço.
        await _canal.BasicQosAsync(0, options.Value.Prefetch, global: false, stoppingToken);

        var consumidor = new AsyncEventingBasicConsumer(_canal);
        consumidor.ReceivedAsync += (_, ea) => TratarAsync(ea, stoppingToken);

        await _canal.BasicConsumeAsync(
            queue: Topologia.FilaSolicitacoes,
            autoAck: false,
            consumer: consumidor,
            cancellationToken: stoppingToken);

        logger.LogInformation(
            "Consumindo {Fila} com prefetch {Prefetch}",
            Topologia.FilaSolicitacoes, options.Value.Prefetch);

        try
        {
            await Task.Delay(Timeout.Infinite, stoppingToken);
        }
        catch (OperationCanceledException)
        {
            logger.LogInformation("Encerrando o consumidor");
        }
    }

    private async Task TratarAsync(BasicDeliverEventArgs ea, CancellationToken ct)
    {
        var canal = _canal!;
        var protocolo = ea.BasicProperties.MessageId ?? "(sem message_id)";

        try
        {
            var solicitacao = Desserializar(ea);

            using var escopo = escopos.CreateScope();
            var processador = escopo.ServiceProvider.GetRequiredService<ProcessadorMatricula>();

            var (resultado, jaProcessado) = await processador.ProcessarAsync(solicitacao, ct);

            if (jaProcessado)
            {
                // Entrega repetida: as regras não rodam de novo e nenhuma vaga é ocupada.
                // O resultado guardado é republicado porque o serviço pode ter caído entre
                // gravar a matrícula e publicar; o Serviço de Notificação descarta a repetição
                // pelo message_id.
                logger.LogWarning("Protocolo {Protocolo} já processado; republicando o resultado",
                    solicitacao.Protocolo);
            }

            await publicador.PublicarAsync(resultado, ct);
            await canal.BasicAckAsync(ea.DeliveryTag, multiple: false, ct);
        }
        catch (MensagemInvalidaException ex)
        {
            // Erro permanente: reject sem requeue manda direto para a matricula.dlx -> matricula.dlq.
            logger.LogError("Mensagem inválida ({Protocolo}): {Erro}. Enviando para a DLQ", protocolo, ex.Message);
            await canal.BasicRejectAsync(ea.DeliveryTag, requeue: false, CancellationToken.None);
        }
        catch (OperationCanceledException) when (ct.IsCancellationRequested)
        {
            // Serviço parando no meio do processamento: devolve a mensagem para a fila.
            await canal.BasicRejectAsync(ea.DeliveryTag, requeue: true, CancellationToken.None);
        }
        catch (Exception ex)
        {
            // Erro transitório: com requeue o broker tenta de novo (5, 10 e 15 s).
            // Depois do delivery-limit da policy, a própria fila manda para a DLQ.
            logger.LogError(ex, "Falha ao processar o protocolo {Protocolo}; devolvendo para a fila", protocolo);
            await canal.BasicRejectAsync(ea.DeliveryTag, requeue: true, CancellationToken.None);
        }
    }

    private static MatriculaSolicitada Desserializar(BasicDeliverEventArgs ea)
    {
        try
        {
            return JsonSerializer.Deserialize<MatriculaSolicitada>(ea.Body.Span, MensagemJson.Opcoes)
                   ?? throw new MensagemInvalidaException("Corpo da mensagem vazio");
        }
        catch (JsonException ex)
        {
            throw new MensagemInvalidaException($"JSON inválido: {ex.Message}", ex);
        }
    }

    public override async Task StopAsync(CancellationToken cancellationToken)
    {
        await base.StopAsync(cancellationToken);

        if (_canal is not null)
        {
            if (_canal.IsOpen) await _canal.CloseAsync(cancellationToken);
            await _canal.DisposeAsync();
        }
    }
}