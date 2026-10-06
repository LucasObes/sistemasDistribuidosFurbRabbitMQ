# Testes e diagnóstico

Todos os comandos partem da raiz e utilizam PHP/Composer dentro do Docker.
Primeiro conclua os [pré-requisitos](pre-requisitos.md).

`./scripts/testar.ps1` (ou `./scripts/testar.sh`) executa as verificações
automáticas e um teste de ponta a ponta que publica uma matrícula de verdade e
confere o resultado no portal e o e-mail no Mailpit. Use as seções abaixo quando
algo falhar ou para testar um serviço isoladamente.

## Verificações automáticas

```powershell
docker compose exec frontend composer cs
docker compose exec frontend composer test
docker compose exec frontend php tests/permissions.php
```

`cs` verifica PSR-12 e as convenções adicionais do projeto. Os testes exercitam
autenticação, catálogo (inclusive com a API fora do ar), validação da grade,
isolamento por aluno, idempotência, falhas de publicação, resultados
integral/parcial/rejeitado e resolução das dependências. Utilizam uma API de
catálogo simulada, um publicador controlado e o Redis real sob um prefixo
aleatório apagado no fim, sem criar matrículas no portal. O teste de permissões
utiliza o broker real e deve confirmar que o usuário `portal` não pode consumir
notificações nem publicar resultados.

O `testar` também chama `GET /api/turmas` no Serviço Acadêmico e confere que a
lista não vem vazia, e cadastra um aluno novo (`teste-…`) no Serviço de Usuários,
confere o login dele e o usa no fluxo de ponta a ponta. Assim o fluxo também
exercita a consulta do Serviço Acadêmico ao Serviço de Usuários, e o resultado não
depende das matrículas feitas antes.

## Teste manual do portal

1. Abra [a tela de entrada](http://localhost:8080/entrar).
2. Confira o erro de senha incorreta e depois entre com o usuário `2021000123`
   e a senha configurada em `APP_DEMO_PASSWORD` (padrão `matricula123`).
3. Confira que a grade semanal (segunda a sexta, 18:00 às 22:00) mostra as turmas,
   os horários e as vagas da [API](http://localhost:5080/api/turmas). Teste busca,
   filtros e resumo de créditos.
4. Escolha `CCP0031 A`: `CCP0040 A` (mesmo horário) e `CCP0031 B` (mesma
   disciplina) ficam bloqueadas, com o motivo no card. Desmarque e elas voltam.
5. Envie a solicitação e anote o protocolo. Em **Minhas solicitações**, clique em
   **Ver turmas**: cada turma aparece como efetivada, recusada (com o motivo) ou
   aguardando análise.
6. Enquanto não houver resultado acadêmico, a situação deve ser **Em processamento**.

## Cadastro e limite de vagas

1. Saia da conta e abra [Criar uma conta](http://localhost:8080/cadastro).
2. Tente um usuário já existente, como `2021000123`: o erro aparece e os campos são
   mantidos. Tente uma senha com menos de 6 caracteres ou uma confirmação diferente.
3. Cadastre um aluno válido. O portal entra direto e mostra a matrícula gerada
   (`2026…`) na mensagem de boas-vindas e na barra lateral.
4. Peça uma turma sem pré-requisito, como `CCP0028 A`. No log do
   `matricula-service` aparece `registrado a partir do Serviço de Usuários`.
5. Repita com outros alunos (numa janela anônima, ou saindo e cadastrando o
   próximo) até a turma lotar. Os pedidos seguintes saem **Rejeitada** · `SEM_VAGA`,
   e o card da turma passa a mostrar **Turma lotada**.

## Fluxo real com o simulador acadêmico

O simulador substitui o C# apenas neste teste. Ele utiliza mensagens reais e grava
um resultado no Redis do portal. O `matricula-service` consome a mesma fila
`matricula.solicitacoes`, então os dois disputariam a solicitação. Pare o C# antes:

```powershell
docker compose stop matricula-service
```

Ao terminar, `docker compose start matricula-service` devolve o fluxo normal.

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

Também é possível gerar uma solicitação de duas disciplinas pelo terminal, para o
aluno de demonstração ou para a matrícula informada:

```powershell
docker compose exec frontend php tests/broker.php --demo-request
docker compose exec frontend php tests/broker.php --demo-request 2026000004
```

Esse comando imprime o protocolo e cria dados reais de demonstração. Utilize-o
no comando `--demo-result`. Esse teste cobre só o portal: não exercita as regras
acadêmicas do C# nem o envio de e-mail pelo Java.

Com o `matricula-service` no ar, o mesmo `--demo-request` percorre o sistema
inteiro — é exatamente o que o `./scripts/testar.ps1` faz. O resultado aparece no
portal e o e-mail correspondente, em <http://localhost:8025>.

## Conferir o RabbitMQ

No [painel](http://localhost:15672), entre como `admin`, usando a senha do `.env`,
e selecione o vhost `matricula`. Em **Queues and Streams**, compare as contagens
antes e depois do teste, considerando mensagens de execuções anteriores.

| Fila | Comportamento esperado |
|---|---|
| `matricula.solicitacoes` | Recebe o pedido; o C# consome e publica o resultado. Permanece pendente se o `matricula-service` estiver parado |
| `matricula.portal.resultados` | Possui um consumidor e processa o resultado do portal |
| `matricula.notificacoes` | Recebe uma cópia do resultado; o Java consome e envia o e-mail. Acumula se o `notificacao` estiver parado |
| `matricula.dlq` | Não deve aumentar em um fluxo válido |

`Ready` indica mensagens aguardando entrega; `Unacked` indica entregas ainda sem
ACK. Uma fila vazia pode significar processamento rápido, não ausência de publicação.
Veja também [o contrato de integração](integracao-rabbitmq.md).

```powershell
docker compose exec rabbitmq rabbitmq-diagnostics -q check_running
docker compose exec rabbitmq rabbitmq-diagnostics -q check_local_alarms
docker compose exec rabbitmq rabbitmqctl list_queues -p matricula name messages_ready messages_unacknowledged consumers
docker compose exec rabbitmq rabbitmqctl list_bindings -p matricula
docker compose logs --tail 100 frontend portal-results matricula-service notificacao rabbitmq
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

Entre novamente e confira se o protocolo e o resultado continuam no histórico
(Redis com AOF) e se as vagas da API continuam descontadas (SQLite do C#).
Mensagens pendentes também devem permanecer nas filas. Não use `down -v` nesse teste.
