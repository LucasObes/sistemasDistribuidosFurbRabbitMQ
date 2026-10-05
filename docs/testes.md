# Testes e diagnóstico

Todos os comandos partem da raiz e utilizam PHP/Composer dentro do Docker.
Primeiro conclua os [pré-requisitos](pre-requisitos.md).

## Verificações automáticas

```powershell
docker compose exec frontend composer cs
docker compose exec frontend composer test
docker compose exec frontend php tests/permissions.php
```

`cs` verifica PSR-12 e as convenções adicionais do projeto. Os testes exercitam
autenticação, validação da grade, isolamento por aluno, idempotência, falhas de
publicação, resultados integral/parcial/rejeitado e resolução das dependências.
Utilizam SQLite em memória e um publicador controlado, sem criar matrículas no
banco do portal. O teste de permissões utiliza o broker real e deve confirmar que
o usuário `portal` não pode consumir notificações nem publicar resultados.

## Teste manual do portal

1. Abra [a tela de entrada](http://localhost:8080/entrar).
2. Confira o erro de senha incorreta e depois entre com a matrícula `2021000123`
   e a senha configurada em `APP_DEMO_PASSWORD` (padrão `matricula123`).
3. Teste busca, filtros e resumo de créditos. Selecione duas disciplinas.
4. Envie a solicitação e anote o protocolo. Confira-o no histórico.
5. A situação deve ser **Em processamento** enquanto não houver resultado acadêmico.

## Fluxo real com o simulador acadêmico

O simulador substitui o C# apenas neste teste. Ele utiliza mensagens reais e grava
um resultado no banco do portal. Execute com o consumidor C# parado, para que ele
não dispute a mesma solicitação.

Com o protocolo recém-criado, execute o comando abaixo, substituindo o exemplo:

```powershell
docker compose run --rm academic-simulator php tests/broker.php --demo-result MAT-2026-2-000002
```

O protocolo deve pertencer ao aluno de demonstração e estar em processamento. A
mensagem correspondente também precisa estar na fila de solicitações. O simulador
verifica JSON, routing key, mensagem persistente, confirmação da publicação e
projeção pelo consumidor `portal-results`.

Atualize a página do protocolo. Com duas disciplinas, o resultado esperado é
**Matrícula parcial**: a primeira disciplina do payload é aceita e as demais são
recusadas por falta de vagas. Com uma disciplina, o resultado é integral. O
simulador não produz rejeição total; esse estado é coberto nos testes em memória.

Também é possível gerar uma solicitação de duas disciplinas pelo terminal:

```powershell
docker compose exec frontend php tests/broker.php --demo-request
```

Esse comando imprime o protocolo e cria dados reais de demonstração. Utilize-o
no comando `--demo-result`. O teste não comprova regras acadêmicas do C# nem envio
de e-mail pelo Java; esses serviços devem ser validados separadamente.

## Conferir o RabbitMQ

No [painel](http://localhost:15672), entre como `admin`, usando a senha do `.env`,
e selecione o vhost `matricula`. Em **Queues and Streams**, compare as contagens
antes e depois do teste, considerando mensagens de execuções anteriores.

| Fila | Comportamento esperado |
|---|---|
| `matricula.solicitacoes` | Recebe o pedido; permanece pendente sem C# ou simulador |
| `matricula.portal.resultados` | Possui um consumidor e processa o resultado do portal |
| `matricula.notificacoes` | Recebe uma cópia do resultado; acumula sem Java |
| `matricula.dlq` | Não deve aumentar em um fluxo válido |

`Ready` indica mensagens aguardando entrega; `Unacked` indica entregas ainda sem
ACK. Uma fila vazia pode significar processamento rápido, não ausência de publicação.
Veja também [o contrato de integração](integracao-rabbitmq.md).

```powershell
docker compose exec rabbitmq rabbitmq-diagnostics -q check_running
docker compose exec rabbitmq rabbitmq-diagnostics -q check_local_alarms
docker compose exec rabbitmq rabbitmqctl list_queues -p matricula name messages_ready messages_unacknowledged consumers
docker compose exec rabbitmq rabbitmqctl list_bindings -p matricula
docker compose logs --tail 100 frontend portal-results rabbitmq
```

O broker deve estar ativo, sem alarmes, e a fila de resultados deve ter um consumidor.
Se o simulador não encontrar o pedido, confira protocolo, situação e consumidor C#.
Se o portal não receber o resultado, confira os logs de `portal-results`, bindings,
permissões e a DLQ. Para acompanhar continuamente:

```powershell
docker compose logs -f portal-results
```

`Ctrl+C` encerra apenas a visualização dos logs.

## Persistência

```powershell
docker compose restart
```

Entre novamente e confira se o protocolo e o resultado continuam no histórico.
Mensagens pendentes também devem permanecer nas filas. Não use `down -v` nesse teste.
