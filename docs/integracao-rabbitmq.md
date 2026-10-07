# Integração com RabbitMQ, C# e Java


Conexão de aplicações executadas no host: `localhost:5672`. Dentro desta rede Compose: `rabbitmq:5672`. O vhost é `matricula` para todos os serviços.

O entrypoint RabbitMQ carrega `rabbitmq/definitions.json` usando as senhas do `.env`. O Portal e os consumidores não declaram filas nem exchanges: os usuários não têm permissão de configuração.

| Serviço | Usuário | Senha do `.env` | Permissão |
|---|---|---|---|
| Administração | `admin` | `RABBITMQ_ADMIN_PASSWORD` | Administração do vhost |
| Portal PHP | `portal` | `RABBITMQ_PORTAL_PASSWORD` | Publicar somente `matricula.solicitada` |
| Acadêmico C# | `academico` | `RABBITMQ_ACADEMICO_PASSWORD` | Consumir solicitações e publicar resultados |
| Notificação Java | `notificacao` | `RABBITMQ_NOTIFICACAO_PASSWORD` | Consumir notificações |
| Acompanhamento do Portal | `portal-resultados` | `RABBITMQ_RESULTADOS_PASSWORD` | Consumir somente `matricula.portal.resultados` |

Os serviços leem `RABBITMQ_HOST`, `RABBITMQ_PORT`, `RABBITMQ_VHOST`, `RABBITMQ_USER` e `RABBITMQ_PASSWORD` do ambiente. As senhas do serviço acadêmico e da administração não são passadas ao frontend.

| Exchange | Tipo | Routing key | Fila |
|---|---|---|---|
| `matricula.eventos` | topic | `matricula.solicitada` | `matricula.solicitacoes` |
| `matricula.eventos` | topic | `matricula.efetivada`, `matricula.rejeitada` | `matricula.notificacoes` |
| `matricula.eventos` | topic | `matricula.efetivada`, `matricula.rejeitada` | `matricula.portal.resultados` |
| `matricula.dlx` | fanout | qualquer | `matricula.dlq` |

As exchanges são duráveis e as filas são quorum queues. A policy `tentativas-matricula` configura DLX, `delivery-limit=3` e atraso progressivo nas três filas de trabalho. A fila adicional `matricula.portal.resultados` guarda uma cópia dos resultados para consulta, sem competir com o consumidor Java. O usuário de acompanhamento possui apenas leitura nessa fila; o usuário produtor continua sem permissão de consumo. O ambiente local tem um único nó RabbitMQ; essa configuração não demonstra tolerância à perda de um nó de um cluster.

Exemplo de solicitação:

```json
{
  "protocolo": "MAT-2026-2-000001",
  "semestre": "2026/2",
  "aluno": {"matricula": "2021000123", "curso": "CCO", "email": "aluno@example.com"},
  "disciplinas": [{"codigo": "CCP0031", "turma": "A"}],
  "solicitadoEm": "2026-10-04T18:00:00-03:00"
}
```

`aluno.email` fornece o contato para a notificação pelo Java. É o e-mail do aluno no Serviço de Usuários: o informado no cadastro do portal ou, para os alunos de demonstração, o de `dados/usuarios.yml` (`aluno@example.com`, que nunca entrega). Para integração real, use o contato institucional.

O C# deve publicar o resultado com o mesmo protocolo, semestre e matrícula:

```json
{
  "protocolo": "MAT-2026-2-000001",
  "semestre": "2026/2",
  "aluno": {"matricula": "2021000123"},
  "disciplinasEfetivadas": [{"codigo": "CCP0031", "turma": "A"}],
  "disciplinasRecusadas": [],
  "efetivadoEm": "2026-10-04T18:00:03-03:00"
}
```

`efetivadoEm` e `solicitadoEm` seguem `yyyy-MM-ddTHH:mm:sszzz`, **sem fração de segundo**: o consumidor do Portal valida com `/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:Z|[+-]\d{2}:\d{2})$/D` e rejeita qualquer outra forma. A serialização padrão do .NET inclui a fração e seria recusada; por isso o C# usa um conversor próprio e o container define `TZ=America/Sao_Paulo`.

Use `matricula.efetivada` se pelo menos uma disciplina foi aceita. Para rejeição total, use `matricula.rejeitada`, lista de efetivadas vazia e todas as disciplinas em `disciplinasRecusadas`, com `motivo` não vazio (`SEM_VAGA`, `PRE_REQUISITO_PENDENTE`, `CHOQUE_HORARIO`, `DISCIPLINA_REPETIDA`, `PENDENCIA_FINANCEIRA` ou `TURMA_INEXISTENTE`). Resultados parciais devem listar todas as disciplinas, cada uma exatamente uma vez. O Portal classifica o resultado como integral, parcial ou rejeitado.

Os códigos de disciplina e turma da solicitação vêm do catálogo do Serviço Acadêmico: o Portal monta a tela com `GET /api/turmas` e só aceita as turmas devolvidas ali. Essa consulta é HTTP síncrona; a mensageria continua responsável apenas pela efetivação da matrícula.

O consumidor do Portal envia mensagens inválidas à DLQ usando `basic.reject` com `requeue=false`. Em falhas transitórias, usa `basic.reject` com `requeue=true`: o RabbitMQ 4.3 incrementa a contagem de falhas e aplica a policy de retentativas e DLQ. Não há republicação pelo consumidor. `basic.nack` não incrementa essa contagem no RabbitMQ 4.3 e não deve ser usado para indicar falhas de processamento. Veja a [documentação de filas quorum](https://www.rabbitmq.com/docs/quorum-queues#poison-message-handling).

O ACK é enviado somente após a gravação do resultado. Em uma queda do processo, o evento pode voltar à fila; a projeção idempotente evita sobrescrever um resultado final. O C# e o Java também precisam confirmar somente após processar e manter sua própria idempotência.


## Configuração da topologia

As definições ficam em `rabbitmq/definitions.json` e são importadas na inicialização.
Reinicie o RabbitMQ para importar alterações compatíveis. A importação não substitui
uma migração de filas existentes: alterações de tipo ou argumentos imutáveis exigem
planejamento específico, preservando mensagens e volumes. Alterações de credenciais
também devem ser conferidas no broker após a recriação dos containers.

Consulte [os pré-requisitos](pre-requisitos.md) e [o roteiro de testes](testes.md).
Cada serviço documenta o próprio lado da integração:
[Portal PHP](../frontend/README.md),
[Serviço Acadêmico C#](../backend/MatriculaService/README.md) e
[Serviço de Notificação Java](../notificacao/README.md).
