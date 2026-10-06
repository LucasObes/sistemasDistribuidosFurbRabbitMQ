# Portal de Matrícula (PHP / Yii2)

A interface do aluno e o **produtor** das mensagens. Busca as turmas e as vagas na
API do Serviço Acadêmico (C#), que é o dono do catálogo, valida a seleção contra
essa lista, grava o protocolo no Redis e publica `matricula.solicitada`. A resposta
ao aluno não espera o processamento acadêmico: o protocolo volta na hora e a
situação fica **Em processamento** até o resultado chegar.

O portal não tem banco próprio. Usuários e senhas ficam no Serviço de Usuários (C#):
a tela de cadastro (`/cadastro`) e o login chamam a API dele, e a identidade do
aluno fica numa cópia na sessão. No Redis (banco 1, chaves `portal:*`) ficam:

| Chave | Conteúdo |
|---|---|
| `portal:sequencia:{semestre}` | Contador do protocolo (`INCR`) |
| `portal:solicitacao:{protocolo}` | Hash com a mensagem, a situação e o resultado |
| `portal:token:{token}` | Protocolo já reservado para o token do formulário (reenvio idempotente) |
| `portal:aluno:{matricula}` | Protocolos do aluno, ordenados por data |
| `portal:catalogo:{semestre}` | Última resposta da API, usada só se o Serviço Acadêmico estiver fora do ar |

Este diretório também contém o consumidor `portal-results`, um comando de console
Yii que lê a fila `matricula.portal.resultados` e projeta o resultado no Redis do
portal. São dois containers a partir da mesma imagem.

Veja o [README do projeto](../README.md) para a visão geral e os contratos das
mensagens.

## Como rodar

```powershell
docker compose up -d --build frontend portal-results
```

Acesse <http://localhost:8080/entrar> e entre com o usuário `2021000123` e a
senha de `dados/usuarios.yml` (padrão `matricula123`), ou crie uma conta em
<http://localhost:8080/cadastro>. O cadastro pede usuário, e-mail e senha, devolve
um número de matrícula e já entra no portal.

PHP, Apache e Composer rodam no container. O diretório é montado em
`/var/www/html`, então editar o código reflete na hora — **menos** no consumidor,
que é um processo contínuo:

```powershell
docker compose restart portal-results
```

## Telas

| Rota | Tela |
|---|---|
| `/entrar` e `/cadastro` | Login e cadastro, pelo Serviço de Usuários |
| `/` | **Grade semanal**: colunas de segunda a sexta, linhas das 18:00 às 22:00 em faixas de uma hora. Cada turma é um card que ocupa as faixas do seu horário; turmas sobrepostas no mesmo dia ficam lado a lado. Escolher uma turma bloqueia as que chocam com ela e as outras turmas da mesma disciplina, com o motivo no card. Turmas sem lugar na grade (sábado, outro horário) aparecem numa lista abaixo. O servidor repete essas validações no envio |
| `/solicitacoes` | Protocolos do aluno. **Ver turmas** expande cada um e mostra as turmas efetivadas, recusadas (com o motivo) e aguardando análise |
| `/protocolo/{protocolo}` | Acompanhamento de um protocolo |

A posição na grade e a regra de choque ficam em `services/WeekScheduleService.php`
(PHP) e em `web/js/portal.js` (a mesma regra, para bloquear na hora).

## Verificar

```powershell
docker compose exec frontend composer cs
docker compose exec frontend composer test
docker compose exec frontend php tests/permissions.php
```

`cs` verifica PSR-12 e as convenções do projeto; `cs:fix` corrige o que dá.
`test` exercita autenticação (com um Serviço de Usuários simulado), catálogo (com
uma API simulada, inclusive fora do ar), validação da grade, isolamento por aluno,
idempotência, falhas de publicação
e os resultados integral, parcial e rejeitado. Os testes usam o Redis real com um
prefixo aleatório (`teste:…`), apagado no fim, sem tocar nas solicitações do
portal. `permissions.php` usa o broker real e confirma que o usuário `portal` não
consegue consumir notificações nem publicar resultados.

## Configuração

Além das variáveis do RabbitMQ, definidas no `docker-compose.yml`:

| Variável | Padrão | Uso |
|---|---|---|
| `ACADEMICO_API_URL` | `http://matricula-service:8080` | API do catálogo do Serviço Acadêmico |
| `USUARIOS_API_URL` | `http://usuario-service:8080` | API de cadastro e login do Serviço de Usuários |
| `REDIS_HOST` / `REDIS_PORT` | `redis` / `6379` | Redis das solicitações |
| `REDIS_DATABASE` | `1` | O banco `0` é o cache do Serviço Acadêmico |
| `REDIS_PASSWORD` | `REDIS_PASSWORD` do `.env` | |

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