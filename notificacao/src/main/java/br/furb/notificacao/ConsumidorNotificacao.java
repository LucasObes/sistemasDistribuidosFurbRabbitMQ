package br.furb.notificacao;

import com.fasterxml.jackson.core.JsonProcessingException;
import com.fasterxml.jackson.databind.ObjectMapper;
import com.rabbitmq.client.Channel;
import com.rabbitmq.client.Delivery;
import org.slf4j.Logger;
import org.slf4j.LoggerFactory;

import java.io.IOException;
import java.util.List;
import java.util.Map;

public class ConsumidorNotificacao {

    private static final Logger log = LoggerFactory.getLogger(ConsumidorNotificacao.class);

    private static final Map<String, String> MOTIVOS = Map.of(
            "SEM_VAGA", "sem vaga na turma",
            "CHOQUE_HORARIO", "choque de horário",
            "PRE_REQUISITO_PENDENTE", "pré-requisito não cumprido",
            "DISCIPLINA_REPETIDA", "disciplina já cursada ou já matriculada",
            "PENDENCIA_FINANCEIRA", "pendência financeira",
            "TURMA_INEXISTENTE", "turma não oferecida no semestre");

    private final Channel canal;
    private final ServicoEmail email;
    private final String destinatarioPadrao;
    private final ObjectMapper json = new ObjectMapper();

    public ConsumidorNotificacao(Channel canal, ServicoEmail email, String destinatarioPadrao) {
        this.canal = canal;
        this.email = email;
        this.destinatarioPadrao = destinatarioPadrao;
    }

    public void receber(String consumerTag, Delivery entrega) throws IOException {
        long tag = entrega.getEnvelope().getDeliveryTag();
        String routingKey = entrega.getEnvelope().getRoutingKey();
        int tentativa = tentativa(entrega);

        try {
            ResultadoMatricula resultado = ler(entrega.getBody());
            switch (routingKey) {
                case "matricula.efetivada" -> notificarEfetivada(resultado);
                case "matricula.rejeitada" -> notificarRejeitada(resultado);
                default -> throw new MensagemInvalidaException("routing key inesperada: " + routingKey);
            }
            canal.basicAck(tag, false);

        } catch (MensagemInvalidaException e) {
            // erro permanente: vai direto para a DLQ, sem gastar tentativas
            log.error("Mensagem inválida ({}), enviada para a DLQ: {}", routingKey, e.getMessage());
            canal.basicReject(tag, false);

        } catch (Exception e) {
            // erro transitório: o broker espera e entrega de novo (após 3 falhas, manda para a DLQ).
            // Tem que ser basicReject: no RabbitMQ 4.3 o basicNack não conta como tentativa.
            log.warn("Falha na tentativa {} ({}): {}. Mensagem devolvida ao broker (nova tentativa ou DLQ, conforme a policy).",
                    tentativa, routingKey, e.getMessage());
            canal.basicReject(tag, true);
        }
    }

    private ResultadoMatricula ler(byte[] corpo) {
        ResultadoMatricula resultado;
        try {
            resultado = json.readValue(corpo, ResultadoMatricula.class);
        } catch (JsonProcessingException e) {
            throw new MensagemInvalidaException("JSON inválido", e);
        } catch (IOException e) {
            throw new MensagemInvalidaException("não foi possível ler a mensagem", e);
        }
        if (resultado == null || vazio(resultado.protocolo())) {
            throw new MensagemInvalidaException("campo protocolo ausente");
        }
        if (resultado.aluno() == null || vazio(resultado.aluno().matricula())) {
            throw new MensagemInvalidaException("campo aluno.matricula ausente");
        }
        return resultado;
    }

    private void notificarEfetivada(ResultadoMatricula r) {
        String situacao = r.recusadas().isEmpty() ? "confirmada" : "confirmada parcialmente";
        StringBuilder corpo = new StringBuilder()
                .append("Olá,\n\n")
                .append("Sua solicitação de matrícula ").append(r.protocolo()).append(" foi processada.\n\n")
                .append("Disciplinas confirmadas:\n").append(listar(r.efetivadas()));
        if (!r.recusadas().isEmpty()) {
            corpo.append("\nDisciplinas não confirmadas:\n").append(listar(r.recusadas()));
        }
        enviar(r, "Matrícula " + r.semestre() + " " + situacao + " - protocolo " + r.protocolo(), corpo);
    }

    private void notificarRejeitada(ResultadoMatricula r) {
        StringBuilder corpo = new StringBuilder()
                .append("Olá,\n\n")
                .append("Sua solicitação de matrícula ").append(r.protocolo()).append(" não pôde ser efetivada.\n");
        if (!vazio(r.motivo())) {
            corpo.append("Motivo: ").append(motivo(r.motivo())).append("\n");
        }
        if (!r.recusadas().isEmpty()) {
            corpo.append("\nDisciplinas solicitadas:\n").append(listar(r.recusadas()));
        }
        enviar(r, "Matrícula " + r.semestre() + " não efetivada - protocolo " + r.protocolo(), corpo);
    }

    private void enviar(ResultadoMatricula r, String assunto, StringBuilder corpo) {
        corpo.append("\nSecretaria Acadêmica\n");
        // o e-mail que vem na mensagem tem prioridade sobre o padrão do .env
        String destinatario = vazio(r.aluno().email()) ? destinatarioPadrao : r.aluno().email();
        email.enviar(destinatario, r.aluno().matricula(), assunto, corpo.toString());
    }

    private String listar(List<ResultadoMatricula.Disciplina> disciplinas) {
        if (disciplinas.isEmpty()) {
            return "  (nenhuma)\n";
        }
        StringBuilder sb = new StringBuilder();
        for (ResultadoMatricula.Disciplina d : disciplinas) {
            sb.append("  - ").append(d.codigo()).append(" (turma ").append(d.turma()).append(")");
            if (!vazio(d.motivo())) {
                sb.append(": ").append(motivo(d.motivo()));
            }
            sb.append("\n");
        }
        return sb.toString();
    }

    private String motivo(String codigo) {
        return MOTIVOS.getOrDefault(codigo, codigo);
    }

    private int tentativa(Delivery entrega) {
        Map<String, Object> headers = entrega.getProperties().getHeaders();
        Object reentregas = headers == null ? null : headers.get("x-delivery-count");
        return reentregas instanceof Number n ? n.intValue() + 1 : 1;
    }

    private static boolean vazio(String s) {
        return s == null || s.isBlank();
    }
}
