package br.furb.notificacao;

import com.fasterxml.jackson.annotation.JsonIgnoreProperties;

import java.util.List;

/**
 * Corpo das mensagens matricula.efetivada e matricula.rejeitada,
 * publicadas pelo Serviço Acadêmico.
 */
@JsonIgnoreProperties(ignoreUnknown = true)
public record ResultadoMatricula(
        String protocolo,
        String semestre,
        Aluno aluno,
        List<Disciplina> disciplinasEfetivadas,
        List<Disciplina> disciplinasRecusadas,
        String motivo) {

    /** email é opcional: quando ausente, é usado o EMAIL_DESTINATARIO_PADRAO do .env */
    @JsonIgnoreProperties(ignoreUnknown = true)
    public record Aluno(String matricula, String email) {
    }

    @JsonIgnoreProperties(ignoreUnknown = true)
    public record Disciplina(String codigo, String turma, String motivo) {
    }

    public List<Disciplina> efetivadas() {
        return disciplinasEfetivadas == null ? List.of() : disciplinasEfetivadas;
    }

    public List<Disciplina> recusadas() {
        return disciplinasRecusadas == null ? List.of() : disciplinasRecusadas;
    }
}
