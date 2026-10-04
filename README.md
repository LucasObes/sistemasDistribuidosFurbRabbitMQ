# sistemasDistribuidosFurbRabbitMQ

Trabalho prático de Sistemas Distribuídos (FURB): sistema de matrícula acadêmica com comunicação assíncrona via RabbitMQ.

- **Portal de Matrícula** (PHP / Yii2): publica `matricula.solicitada`
- **Serviço Acadêmico** (C#): consome as solicitações e publica `matricula.efetivada` / `matricula.rejeitada`
- **Serviço de Notificação** (Java): consome os resultados e avisa o aluno

## Configuração

As senhas ficam no arquivo `.env`, que não vai para o Git. Crie o seu a partir do modelo e preencha as senhas:

```bash
cp .env.example .env
```

Sem o `.env` preenchido o `docker compose` não sobe e avisa qual variável está faltando.

## RabbitMQ

```bash
docker compose up -d rabbitmq
```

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
| `matricula.dlx` (fanout) | — | `matricula.dlq` |

As filas são quorum queues. A policy `tentativas-matricula` aplica nas duas primeiras filas o limite de 3 novas tentativas, a espera entre elas e o envio para a `matricula.dlx`.

### Comandos

- `docker compose logs -f rabbitmq`: acompanha o log
- `docker compose stop rabbitmq`: para o broker sem perder as mensagens
- `docker compose down -v`: apaga tudo; na próxima subida a topologia é recriada do zero (usar depois de alterar o `definitions.json`)

Trocou uma senha no `.env`? Basta rodar `docker compose up -d rabbitmq` de novo.
