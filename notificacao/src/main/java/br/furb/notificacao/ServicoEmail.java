package br.furb.notificacao;

import jakarta.mail.Address;
import jakarta.mail.AuthenticationFailedException;
import jakarta.mail.Message;
import jakarta.mail.MessagingException;
import jakarta.mail.SendFailedException;
import jakarta.mail.Session;
import jakarta.mail.Transport;
import jakarta.mail.internet.AddressException;
import jakarta.mail.internet.InternetAddress;
import jakarta.mail.internet.MimeMessage;
import org.slf4j.Logger;
import org.slf4j.LoggerFactory;

import javax.net.ssl.SSLException;
import java.io.UnsupportedEncodingException;
import java.util.Date;
import java.util.Properties;

/**
 * Envia o e-mail pelo servidor SMTP configurado no .env.
 * Sem SMTP configurado, apenas escreve o e-mail no log.
 */
public class ServicoEmail {

    private static final Logger log = LoggerFactory.getLogger(ServicoEmail.class);

    /** seguranca: starttls (porta 587), ssl (porta 465) ou nenhuma */
    public record ConfigSmtp(String host, int porta, String usuario, String senha,
                             String remetente, String seguranca) {
    }

    private final ConfigSmtp config;
    private final Session sessao;
    private final boolean simularFalha;

    public ServicoEmail(ConfigSmtp config, boolean simularFalha) {
        this.config = config;
        this.simularFalha = simularFalha;
        this.sessao = config == null ? null : Session.getInstance(propriedades(config));
    }

    public boolean usaSmtp() {
        return sessao != null;
    }

    /**
     * Testa a conexão e o login no SMTP ao iniciar o serviço.
     * Erro de configuração (login ou TLS) impede o serviço de subir; servidor fora do ar só gera um aviso.
     */
    public void verificarConexao() {
        if (!usaSmtp()) {
            return;
        }
        try (Transport transport = sessao.getTransport("smtp")) {
            transport.connect(config.host(), config.porta(), config.usuario(), config.senha());
            log.info("SMTP {}:{} conectado ({})", config.host(), config.porta(),
                    config.usuario() == null ? "sem autenticação" : "usuário " + config.usuario());
        } catch (AuthenticationFailedException e) {
            throw new IllegalStateException("O servidor SMTP recusou o usuário ou a senha, confira o .env", e);
        } catch (MessagingException e) {
            if (temCausa(e, SSLException.class)) {
                throw new IllegalStateException("Falha ao ativar a criptografia com o SMTP (" + causaRaiz(e)
                        + "). Confira SMTP_SEGURANCA e se o SMTP_HOST é o mesmo nome do certificado do servidor", e);
            }
            log.warn("SMTP {}:{} inacessível agora ({}). Os envios serão tentados quando as mensagens chegarem.",
                    config.host(), config.porta(), causaRaiz(e));
        }
    }

    public void enviar(String destinatario, String matriculaAluno, String assunto, String corpo) {
        if (simularFalha) {
            throw new FalhaTransitoriaException("servidor de e-mail indisponível (simulação)");
        }
        if (!usaSmtp()) {
            String para = destinatario == null ? "aluno " + matriculaAluno : destinatario;
            log.info("E-mail (somente log, SMTP não configurado) para {}\n  Assunto: {}\n{}",
                    para, assunto, corpo.indent(2).stripTrailing());
            return;
        }
        if (destinatario == null) {
            throw new MensagemInvalidaException(
                    "mensagem sem aluno.email e EMAIL_DESTINATARIO_PADRAO não definido no .env");
        }

        try {
            MimeMessage mensagem = new MimeMessage(sessao);
            mensagem.setFrom(new InternetAddress(config.remetente(), "Sistema de Matrícula", "UTF-8"));
            mensagem.setRecipient(Message.RecipientType.TO, new InternetAddress(destinatario, true));
            mensagem.setSubject(assunto, "UTF-8");
            mensagem.setText(corpo, "UTF-8");
            mensagem.setSentDate(new Date());
            Transport.send(mensagem, config.usuario(), config.senha());
            log.info("E-mail enviado para {} - {}", destinatario, assunto);

        } catch (AddressException e) {
            throw new MensagemInvalidaException("endereço de e-mail inválido: " + destinatario, e);
        } catch (SendFailedException e) {
            // endereço recusado pelo servidor (ex.: caixa inexistente) não adianta tentar de novo
            Address[] invalidos = e.getInvalidAddresses();
            if (invalidos != null && invalidos.length > 0) {
                throw new MensagemInvalidaException("destinatário recusado pelo SMTP: " + destinatario, e);
            }
            throw new FalhaTransitoriaException("envio recusado temporariamente pelo SMTP: " + e.getMessage());
        } catch (MessagingException e) {
            throw new FalhaTransitoriaException("falha no SMTP: " + causaRaiz(e));
        } catch (UnsupportedEncodingException e) {
            throw new IllegalStateException(e);
        }
    }

    private static String causaRaiz(Throwable e) {
        while (e.getCause() != null) {
            e = e.getCause();
        }
        return e.getMessage();
    }

    private static boolean temCausa(Throwable e, Class<? extends Throwable> tipo) {
        for (; e != null; e = e.getCause()) {
            if (tipo.isInstance(e)) {
                return true;
            }
        }
        return false;
    }

    private static Properties propriedades(ConfigSmtp c) {
        Properties p = new Properties();
        p.put("mail.smtp.host", c.host());
        p.put("mail.smtp.port", String.valueOf(c.porta()));
        p.put("mail.smtp.auth", String.valueOf(c.usuario() != null));
        // sem timeout, um SMTP travado prenderia o consumidor indefinidamente
        p.put("mail.smtp.connectiontimeout", "10000");
        p.put("mail.smtp.timeout", "10000");
        p.put("mail.smtp.writetimeout", "10000");
        switch (c.seguranca()) {
            case "starttls" -> {
                p.put("mail.smtp.starttls.enable", "true");
                p.put("mail.smtp.starttls.required", "true");
            }
            case "ssl" -> p.put("mail.smtp.ssl.enable", "true");
            case "nenhuma" -> { }
            default -> throw new IllegalStateException(
                    "SMTP_SEGURANCA inválido: " + c.seguranca() + " (use starttls, ssl ou nenhuma)");
        }
        return p;
    }
}
