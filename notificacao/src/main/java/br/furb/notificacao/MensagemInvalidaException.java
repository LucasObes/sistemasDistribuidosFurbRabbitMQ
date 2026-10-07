package br.furb.notificacao;

/**
 * Erro permanente: o problema está na própria mensagem, tentar de novo não resolve.
 */
public class MensagemInvalidaException extends RuntimeException {

    public MensagemInvalidaException(String mensagem) {
        super(mensagem);
    }

    public MensagemInvalidaException(String mensagem, Throwable causa) {
        super(mensagem, causa);
    }
}
