package br.furb.notificacao;

import com.rabbitmq.client.AuthenticationFailureException;
import com.rabbitmq.client.Channel;
import com.rabbitmq.client.Connection;
import com.rabbitmq.client.ConnectionFactory;
import org.slf4j.Logger;
import org.slf4j.LoggerFactory;

public class Main {

    private static final Logger log = LoggerFactory.getLogger(Main.class);

    private static final String FILA = "matricula.notificacoes";

    public static void main(String[] args) throws Exception {
        ConnectionFactory factory = new ConnectionFactory();
        factory.setHost(env("RABBITMQ_HOST", "localhost"));
        factory.setPort(Integer.parseInt(env("RABBITMQ_PORT", "5672")));
        factory.setVirtualHost(env("RABBITMQ_VHOST", "matricula"));
        factory.setUsername(env("RABBITMQ_USER", "notificacao"));
        factory.setPassword(envObrigatoria("RABBITMQ_PASSWORD"));

        int prefetch = Integer.parseInt(env("PREFETCH", "10"));
        boolean simularFalha = Boolean.parseBoolean(env("SIMULAR_FALHA_EMAIL", "false"));
        String destinatarioPadrao = env("EMAIL_DESTINATARIO_PADRAO", null);

        ServicoEmail email = new ServicoEmail(configSmtp(), simularFalha);
        if (email.usaSmtp()) {
            email.verificarConexao();
        } else {
            log.info("SMTP não configurado (SMTP_HOST vazio): os e-mails serão apenas escritos no log");
        }

        Connection conexao = conectar(factory);
        Channel canal = conexao.createChannel();
        canal.basicQos(prefetch);

        ConsumidorNotificacao consumidor = new ConsumidorNotificacao(canal, email, destinatarioPadrao);
        canal.basicConsume(FILA, false, consumidor::receber,
                tag -> log.warn("Consumo da fila {} cancelado pelo broker", FILA));

        log.info("Aguardando mensagens na fila {} (prefetch {}, simular falha de e-mail: {})",
                FILA, prefetch, simularFalha);

        Runtime.getRuntime().addShutdownHook(new Thread(() -> {
            log.info("Encerrando o serviço de notificação");
            try {
                conexao.close();
            } catch (Exception ignored) {
            }
        }));
    }

    private static ServicoEmail.ConfigSmtp configSmtp() {
        String host = env("SMTP_HOST", null);
        if (host == null) {
            return null;
        }
        String usuario = env("SMTP_USUARIO", null);
        String senha = env("SMTP_SENHA", null);
        if (usuario != null && senha == null) {
            throw new IllegalStateException("SMTP_USUARIO definido mas SMTP_SENHA está vazia no .env");
        }
        String remetente = env("SMTP_REMETENTE", usuario);
        if (remetente == null) {
            throw new IllegalStateException("Defina SMTP_REMETENTE ou SMTP_USUARIO no .env");
        }
        return new ServicoEmail.ConfigSmtp(
                host,
                Integer.parseInt(env("SMTP_PORTA", "587")),
                usuario,
                senha,
                remetente,
                env("SMTP_SEGURANCA", "starttls").toLowerCase());
    }

    private static Connection conectar(ConnectionFactory factory) throws Exception {
        for (int tentativa = 1; ; tentativa++) {
            try {
                return factory.newConnection("servico-notificacao");
            } catch (AuthenticationFailureException e) {
                throw new IllegalStateException("Usuário ou senha do RabbitMQ inválidos, confira o .env", e);
            } catch (Exception e) {
                if (tentativa == 10) {
                    throw e;
                }
                log.warn("RabbitMQ indisponível ({}), tentando de novo em 3 s", e.getMessage());
                Thread.sleep(3000);
            }
        }
    }

    private static String env(String nome, String padrao) {
        String valor = System.getenv(nome);
        return valor == null || valor.isBlank() ? padrao : valor;
    }

    private static String envObrigatoria(String nome) {
        String valor = System.getenv(nome);
        if (valor == null || valor.isBlank()) {
            throw new IllegalStateException("Variável de ambiente " + nome + " não definida");
        }
        return valor;
    }
}
