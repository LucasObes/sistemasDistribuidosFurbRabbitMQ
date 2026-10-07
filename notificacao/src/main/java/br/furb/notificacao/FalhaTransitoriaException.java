package br.furb.notificacao;

/**
 * Erro transitório: causado pelo ambiente (ex.: servidor de e-mail fora do ar),
 * a mesma mensagem tende a funcionar numa nova tentativa.
 */
public class FalhaTransitoriaException extends RuntimeException {

    public FalhaTransitoriaException(String mensagem) {
        super(mensagem);
    }
}
