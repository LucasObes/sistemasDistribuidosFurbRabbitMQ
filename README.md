# Sistema de Matrícula Acadêmica com RabbitMQ

Portal PHP em Yii2 para o trabalho de Sistemas Distribuídos da FURB. O aluno monta
sua grade, recebe um protocolo e acompanha o resultado publicado pelo serviço
acadêmico. A comunicação entre serviços utiliza RabbitMQ.

## Documentação

- [Pré-requisitos e primeira execução](docs/pre-requisitos.md): Docker, `.env`, portas,
  inicialização, Windows/WSL e configuração do editor.
- [Testes e diagnóstico](docs/testes.md): verificações automáticas, portal, mensagens,
  simulador acadêmico e resultados esperados.
- [Integração RabbitMQ, C# e Java](docs/integracao-rabbitmq.md): usuários, permissões,
  filas, exchanges, contratos JSON, confirmações e retentativas.
- [Desenvolvimento e organização](docs/desenvolvimento.md): serviços, injeção de
  dependência, views, padrões de código e persistência.

## Executar

Configure o `.env` seguindo os [pré-requisitos](docs/pre-requisitos.md) antes de
iniciar. Execute na raiz, onde está `docker-compose.yml`:

```powershell
docker compose up -d --build
docker compose ps
```

O frontend instala as dependências pelo Composer dentro do Docker na primeira
inicialização. Aguarde `frontend` e `rabbitmq` ficarem saudáveis e `portal-results`
estar em execução.

- Portal: [localhost:8080](http://localhost:8080).
- Administração RabbitMQ: [localhost:15672](http://localhost:15672).
- Aluno de demonstração: `2021000123` / senha padrão `matricula123`.
- Administração do broker: usuário `admin`, senha `RABBITMQ_ADMIN_PASSWORD` do `.env`.

## Fluxo implementado

1. Login de demonstração, sessão e proteção CSRF.
2. Escolha de disciplinas, busca, filtros, resumo de créditos e validação no servidor.
3. Reserva persistente de protocolo e chave de idempotência em SQLite.
4. Publicação de JSON em `matricula.eventos`, com routing key `matricula.solicitada`,
   mensagem persistente, publisher confirm e verificação de retorno obrigatório.
5. Acompanhamento por protocolo. Em falhas de publicação, a mesma solicitação pode
   ser reenviada, preservando protocolo, conteúdo e timestamp.
6. O consumidor `portal-results` recebe os eventos acadêmicos e grava o resultado
   antes de confirmar a mensagem. A atualização é idempotente.

O Compose executa o portal, seu consumidor de resultados, o RabbitMQ, o Serviço
Acadêmico (C#) e o Serviço de Notificação (Java). Com o `matricula-service` parado,
a solicitação se acumula na fila e o portal a mostra como em processamento; com o
`notificacao` parado, os resultados ficam na `matricula.notificacoes`, mas o portal
continua apresentando o resultado normalmente.

Login, aluno, catálogo, horários e vagas são dados locais de demonstração. As vagas
são estimativas; o portal não aprova matrículas, aplica regras acadêmicas ou envia
e-mails. Essas responsabilidades pertencem aos serviços externos.

## Verificar e encerrar

```powershell
docker compose exec frontend composer cs
docker compose exec frontend composer test
docker compose exec frontend php tests/permissions.php
docker compose down
```

`down` preserva os volumes. `down -v` remove dependências, protocolos e mensagens
armazenados nos volumes deste projeto. Veja o [roteiro completo de testes](docs/testes.md)
para conferir o fluxo real de mensagens.

## RabbitMQ

Ao subir, o broker cria sozinho o vhost, os usuários, as permissões, as exchanges, as filas e a policy de tentativas (`rabbitmq/definitions.json`). As senhas dos usuários vêm do `.env`.

Tela de administração: <http://localhost:15672> (usuário `admin`, senha `RABBITMQ_ADMIN_PASSWORD` do `.env`).

### Conexão

- **Host:** `rabbitmq` dentro do Docker Compose, `localhost` fora dele
- **Porta:** `5672`
- **Vhost:** `matricula` (o vhost padrão `/` não existe)

| Serviço | Usuário | Senha (`.env`) | Publica | Consome |
|---|---|---|---|---|
| Portal | `portal` | `RABBITMQ_PORTAL_PASSWORD` | `matricula.solicitada` | — |
| Acadêmico | `academico` | `RABBITMQ_ACADEMICO_PASSWORD` | `matricula.efetivada`, `matricula.rejeitada` | `matricula.solicitacoes` |
| Notificação | `notificacao` | `RABBITMQ_NOTIFICACAO_PASSWORD` | — | `matricula.notificacoes` |
| Portal (resultados) | `portal-resultados` | `RABBITMQ_RESULTADOS_PASSWORD` | — | `matricula.portal.resultados` |

Todas as publicações vão para a exchange `matricula.eventos`. Qualquer ação fora da tabela é recusada pelo broker (`403 ACCESS_REFUSED`). O usuário `guest` não existe.

Nos serviços, leia os dados de conexão de variáveis de ambiente (`RABBITMQ_HOST`, `RABBITMQ_PORT`, `RABBITMQ_VHOST`, `RABBITMQ_USER`, `RABBITMQ_PASSWORD`) em vez de deixar no código.

### Regras para o código

1. Não declarar exchanges nem filas no código: elas já são criadas pelo broker e os usuários não têm permissão para isso.
2. Publicar com publisher confirms, `delivery_mode = 2`, `content_type = application/json` e o protocolo em `message_id`.
3. Consumir com ack manual e prefetch; dar `ack` só depois de processar.
4. Em caso de erro, usar `basic.reject` (nunca `basic.nack`):
   - erro transitório: `requeue = true`, o broker tenta de novo após 5, 10 e 15 s;
   - erro permanente: `requeue = false`, vai direto para a `matricula.dlq`.

   No RabbitMQ 4.3 o `nack` não conta como tentativa, então a mensagem nunca chegaria na DLQ.

### Topologia

| Exchange | Routing key | Fila |
|---|---|---|
| `matricula.eventos` (topic) | `matricula.solicitada` | `matricula.solicitacoes` |
| `matricula.eventos` (topic) | `matricula.efetivada` | `matricula.notificacoes` |
| `matricula.eventos` (topic) | `matricula.rejeitada` | `matricula.notificacoes` |
| `matricula.eventos` (topic) | `matricula.efetivada`, `matricula.rejeitada` | `matricula.portal.resultados` |
| `matricula.dlx` (fanout) | — | `matricula.dlq` |

As filas são quorum queues. A policy `tentativas-matricula` aplica nas filas de consumo o limite de 3 novas tentativas, a espera entre elas e o envio para a `matricula.dlx`.

### Comandos

- `docker compose logs -f rabbitmq`: acompanha o log
- `docker compose stop rabbitmq`: para o broker sem perder as mensagens
- `docker compose down -v`: apaga tudo; na próxima subida a topologia é recriada do zero (usar depois de alterar o `definitions.json`)

Trocou uma senha no `.env`? Basta rodar `docker compose up -d rabbitmq` de novo.

## Serviço de Notificação (Java)

Consome a fila `matricula.notificacoes` e envia ao aluno um e-mail com o resultado da matrícula.

```bash
docker compose up -d --build rabbitmq notificacao
docker compose logs -f notificacao
```

### Envio de e-mail

Por padrão o Compose sobe junto o **Mailpit**, um servidor SMTP de mentira que captura os e-mails em vez de entregá-los. Não precisa de conta nem de senha: os e-mails aparecem na caixa de entrada web em <http://localhost:8025>, com assunto, corpo e cabeçalhos. É o suficiente para demonstrar o envio.

Para enviar de verdade, configure um SMTP no `.env` (`SMTP_HOST`, `SMTP_PORTA`, `SMTP_SEGURANCA`, `SMTP_USUARIO`, `SMTP_SENHA`, `SMTP_REMETENTE`); os valores do `.env` têm prioridade sobre o Mailpit. No Gmail, a `SMTP_SENHA` é uma senha de app, não a senha da conta.

Destinatário: o campo `aluno.email` da mensagem, se o Serviço Acadêmico enviar; senão, o `EMAIL_DESTINATARIO_PADRAO` do `.env`.

O Portal sempre envia o `aluno.email`, então o `EMAIL_DESTINATARIO_PADRAO` só entra em cena ao publicar a mensagem à mão. Para receber o e-mail do aluno de demonstração em um endereço real, use o `APP_DEMO_EMAIL` do `.env`: vazio, o portal manda `aluno@example.com`, que nunca entrega.

Ao iniciar, o serviço testa o login no SMTP. Usuário ou senha errados, ou falha na criptografia, impedem o serviço de subir (o container fica reiniciando: veja o log).

Se o SMTP for de uma hospedagem compartilhada, o endereço do seu domínio (ex.: `smtp.suaempresa.com.br`) costuma ser só um apelido do servidor da hospedagem, e o certificado vem com o nome do servidor. Nesse caso o log mostra `No subject alternative DNS name matching ...`: use em `SMTP_HOST` o nome que está no certificado.

### Tratamento de erros

- Mensagem válida: envia o e-mail e confirma (`ack`).
- JSON inválido, sem `protocolo` / `aluno.matricula`, e-mail do aluno inválido ou sem destinatário: erro permanente, vai direto para a DLQ.
- SMTP fora do ar ou recusando temporariamente: erro transitório, o broker tenta de novo e, esgotadas as tentativas, manda para a DLQ.

Para demonstrar o retry e a DLQ, suba o serviço simulando o servidor de e-mail fora do ar (ou coloque `SIMULAR_FALHA_EMAIL=true` no `.env`):

```bash
SIMULAR_FALHA_EMAIL=true docker compose up -d notificacao
```

Para testar sem os outros serviços, publique na exchange `matricula.eventos` pela tela de administração, com a routing key `matricula.efetivada` ou `matricula.rejeitada` e um JSON no formato do documento.

Para rodar fora do Docker (pela IDE), defina `RABBITMQ_PASSWORD` com a senha do usuário `notificacao`; os demais valores já têm padrão para `localhost`.
