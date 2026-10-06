# Serviço de Notificação (Java)

Consome a fila `matricula.notificacoes` e envia ao aluno um e-mail com o resultado
da matrícula. É só consumidor: não publica nada e não expõe porta HTTP.

Veja o [README do projeto](../README.md) para a visão geral e os contratos das
mensagens.

## Como rodar

```powershell
docker compose up -d --build notificacao
docker compose logs -f notificacao
```

O Maven e o JDK 21 vivem dentro da imagem — não precisa instalar nada. Para rodar
pela IDE, defina `RABBITMQ_PASSWORD` com a senha do usuário `notificacao`; os
demais valores já têm padrão para `localhost`.

## Envio de e-mail

O Compose sobe junto o **Mailpit**, um servidor SMTP de mentira que captura os
e-mails em vez de entregá-los. Não precisa de conta nem de senha: os e-mails
aparecem na caixa de entrada web em <http://localhost:8025>, com assunto, corpo e
cabeçalhos. É o suficiente para demonstrar o envio.

Para enviar de verdade, configure um SMTP no `.env`. Os valores do `.env` têm
prioridade sobre o Mailpit:

| Variável | Para quê |
|---|---|
| `SMTP_HOST` | Servidor |
| `SMTP_PORTA` | Porta |
| `SMTP_SEGURANCA` | `starttls`, `ssl` ou `nenhuma` |
| `SMTP_USUARIO` | Usuário |
| `SMTP_SENHA` | Senha — no Gmail, uma **senha de app**, não a senha da conta |
| `SMTP_REMETENTE` | Endereço do remetente |
| `EMAIL_DESTINATARIO_PADRAO` | Fallback quando a mensagem não traz `aluno.email` |

O destinatário é o campo `aluno.email` da mensagem. O Portal sempre o envia e o
Serviço Acadêmico o repassa, então o `EMAIL_DESTINATARIO_PADRAO` só entra em cena
ao publicar a mensagem à mão.

Para receber o e-mail em um endereço real, cadastre-se pelo portal
(<http://localhost:8080/cadastro>) com esse e-mail, ou troque o `email` do aluno em
`dados/usuarios.yml` e rode a carga. Os alunos de demonstração usam
`aluno@example.com`, que nunca entrega.

Ao iniciar, o serviço testa o login no SMTP. Usuário ou senha errados, ou falha na
criptografia, impedem o serviço de subir — o container fica reiniciando; veja o log.

Se o SMTP for de uma hospedagem compartilhada, o endereço do seu domínio (ex.:
`smtp.suaempresa.com.br`) costuma ser só um apelido do servidor da hospedagem, e o
certificado vem com o nome do servidor. Nesse caso o log mostra
`No subject alternative DNS name matching ...`: use em `SMTP_HOST` o nome que está
no certificado.

## Tratamento de erros

| Situação | O que acontece |
|---|---|
| Mensagem válida | Envia o e-mail e confirma (`ack`) |
| JSON inválido, sem `protocolo` ou `aluno.matricula`, e-mail inválido ou ausente | Erro permanente: `reject` sem requeue, vai direto para a DLQ |
| SMTP fora do ar ou recusando temporariamente | Erro transitório: `reject` com requeue; o broker tenta de novo e, esgotadas as três tentativas, manda para a DLQ |

Para demonstrar o retry e a DLQ, simule o servidor de e-mail fora do ar:

```powershell
docker compose stop mailpit
```

Ou force a falha com `SIMULAR_FALHA_EMAIL=true` no `.env` e `docker compose up -d
notificacao`.

Para testar sem os outros serviços, publique na exchange `matricula.eventos` pelo
painel de administração, com a routing key `matricula.efetivada` ou
`matricula.rejeitada` e um JSON no formato do documento.

## Estrutura

| Arquivo | Responsabilidade |
|---|---|
| `Main.java` | Ponto de entrada, leitura do ambiente e conexão |
| `ConsumidorNotificacao.java` | Consumo, ack/reject e tradução dos motivos de recusa |
| `ServicoEmail.java` | Montagem e envio da mensagem SMTP |
| `ResultadoMatricula.java` | Contrato do evento recebido |
| `MensagemInvalidaException.java` | Erro permanente |
| `FalhaTransitoriaException.java` | Erro que merece nova tentativa |

Os motivos de recusa são traduzidos para texto em português no mapa `MOTIVOS` de
`ConsumidorNotificacao`. Ele precisa cobrir todos os valores que o C# emite —
`SEM_VAGA`, `PRE_REQUISITO_PENDENTE`, `CHOQUE_HORARIO`, `DISCIPLINA_REPETIDA` e
`PENDENCIA_FINANCEIRA` — senão o aluno recebe o nome cru do enum.