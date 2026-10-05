# Portal de Matrícula (PHP / Yii2)

A interface do aluno e o **produtor** das mensagens. Monta a grade, valida a
seleção, grava o protocolo em SQLite e publica `matricula.solicitada`. A resposta
ao aluno não espera o processamento acadêmico: o protocolo volta na hora e a
situação fica **Em processamento** até o resultado chegar.

Este diretório também contém o consumidor `portal-results`, um comando de console
Yii que lê a fila `matricula.portal.resultados` e projeta o resultado no banco do
portal. São dois containers a partir da mesma imagem.

Veja o [README do projeto](../README.md) para a visão geral e os contratos das
mensagens.

## Como rodar

```powershell
docker compose up -d --build frontend portal-results
```

Acesse <http://localhost:8080/entrar> e entre com a matrícula `2021000123` e a
senha de `APP_DEMO_PASSWORD` (padrão `matricula123`).

PHP, Apache e Composer rodam no container. O diretório é montado em
`/var/www/html`, então editar o código reflete na hora — **menos** no consumidor,
que é um processo contínuo:

```powershell
docker compose restart portal-results
```

## Verificar

```powershell
docker compose exec frontend composer cs
docker compose exec frontend composer test
docker compose exec frontend php tests/permissions.php
```

`cs` verifica PSR-12 e as convenções do projeto; `cs:fix` corrige o que dá.
`test` exercita autenticação, validação da grade, isolamento por aluno,
idempotência, falhas de publicação e os resultados integral, parcial e rejeitado,
tudo em SQLite em memória. `permissions.php` usa o broker real e confirma que o
usuário `portal` não consegue consumir notificações nem publicar resultados.

## Simulador acadêmico

`academic-simulator` (perfil `test`) publica um resultado no lugar do Serviço
Acadêmico, para validar o portal isoladamente:

```powershell
docker compose stop matricula-service
docker compose run --rm academic-simulator php tests/broker.php --demo-result MAT-2026-2-000002
```

**Pare o `matricula-service` antes.** Os dois consomem a mesma fila
`matricula.solicitacoes` e disputariam a mensagem.

## Documentação

- [Pré-requisitos e primeira execução](../docs/pre-requisitos.md)
- [Testes e diagnóstico](../docs/testes.md)
- [Integração RabbitMQ, C# e Java](../docs/integracao-rabbitmq.md)
- [Desenvolvimento e serviços](../docs/desenvolvimento.md)