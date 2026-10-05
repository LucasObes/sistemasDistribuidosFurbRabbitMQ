# Pré-requisitos e primeira execução

## Ferramentas no computador

- Docker Desktop com containers Linux, ou Docker Engine no Linux.
- Docker Compose v2, acessível pelo comando `docker compose`.
- Git para obter e atualizar o repositório.
- Navegador para utilizar o portal e o painel RabbitMQ.
- Acesso à internet na primeira construção, para baixar imagens, pacotes do sistema
  e dependências Composer.

Tudo executa nos containers: PHP, Apache, Composer, .NET SDK, JDK, Maven e RabbitMQ.
Não é necessário instalar nenhum deles no host — nem para o portal, nem para o
Serviço Acadêmico em C#, nem para o Serviço de Notificação em Java.

Instalar o SDK do .NET ou um JDK no host só é útil para abrir esses projetos na IDE
e depurá-los fora do Docker.

## Caminho rápido

Na raiz do repositório, `./scripts/subir.ps1` (ou `./scripts/subir.sh` no Linux e
no WSL) faz tudo o que está descrito neste documento: confere o Docker, cria o
`.env` com senhas aleatórias, constrói as imagens e espera os serviços ficarem
prontos. As seções abaixo descrevem cada passo, para quando algo der errado ou
você quiser fazer à mão.

## Windows e WSL

Abra o Docker Desktop e utilize containers Linux. Se usar o backend WSL 2, habilite
o mecanismo nas configurações do Docker Desktop. Para executar comandos dentro
de uma distribuição WSL, habilite sua integração em **Resources → WSL Integration**.
Com esse backend, os comandos também podem ser executados pelo PowerShell, sem
manter uma segunda cópia do projeto no WSL. Consulte a
[documentação oficial do Docker](https://docs.docker.com/desktop/features/wsl/).

Abra a mesma pasta no terminal, no VS Code e no Codex. Cópias do repositório no
Windows e no WSL não são sincronizadas automaticamente. Execute o Compose na
raiz da cópia que pretende editar, nunca dentro de `frontend/`.

## Verificar Docker e portas

```powershell
docker version
docker compose version
```

`docker version` deve mostrar o cliente e o servidor. Se o servidor não responder,
inicie o Docker Desktop ou o daemon Docker antes de continuar.

| Porta no host | Uso |
|---|---|
| `8080` | Portal PHP |
| `5672` | Conexão AMQP de aplicações externas |
| `15672` | Painel administrativo RabbitMQ |
| `8025` | Caixa de entrada do Mailpit (e-mails do Serviço de Notificação) |

As portas são publicadas apenas em `127.0.0.1`. Elas devem estar disponíveis; outro
projeto ou serviço utilizando uma dessas portas impede a inicialização correspondente.
O nome fixo do container `projeto-rabbitmq` também não pode estar ocupado por outro
container independente.

## Configurar o ambiente

O `./scripts/subir.ps1` já faz isso e preenche as senhas. Para fazer à mão: na
raiz, copie `.env.example` para `.env` somente se o `.env` ainda não existir.

PowerShell:

```powershell
if (-not (Test-Path .env)) { Copy-Item .env.example .env }
```

Linux/WSL:

```bash
test -f .env || cp .env.example .env
```

Preencha os cinco campos obrigatórios com senhas próprias:

| Variável | Usuário RabbitMQ |
|---|---|
| `RABBITMQ_ADMIN_PASSWORD` | `admin` |
| `RABBITMQ_PORTAL_PASSWORD` | `portal` |
| `RABBITMQ_ACADEMICO_PASSWORD` | `academico` |
| `RABBITMQ_NOTIFICACAO_PASSWORD` | `notificacao` |
| `RABBITMQ_RESULTADOS_PASSWORD` | `portal-resultados` |

Todas são necessárias porque a inicialização do broker configura os cinco usuários,
mesmo quando os consumidores C# e Java não estão em execução. Utilize valores em
uma única linha; para senhas com caracteres interpretados pelo Compose, como `$`,
use aspas simples no `.env`, por exemplo `RABBITMQ_PORTAL_PASSWORD='valor$literal'`.
Veja as [regras de interpolação do Compose](https://docs.docker.com/compose/how-tos/environment-variables/variable-interpolation/).
O `.env` é ignorado pelo Git.

| Configuração do portal | Valor inicial e comportamento |
|---|---|
| `APP_SEMESTER` | `2026/2`; formato `AAAA/1` ou `AAAA/2` |
| `APP_DEMO_PASSWORD` | `matricula123`; senha do aluno `2021000123` |
| `APP_DEMO_EMAIL` | Pode ficar vazia; vazia usa `aluno@example.com`, que nunca entrega. Preencha com um endereço real para receber o e-mail do Serviço de Notificação |
| `APP_COOKIE_KEY` | Pode ficar vazia; o entrypoint gera e persiste uma chave |

Alterar o `.env` depois da inicialização exige recriar os containers para atualizar
seu ambiente, usando `docker compose up -d`. Mudanças de senhas também precisam ser
validadas no RabbitMQ; editar o arquivo não prova que as credenciais do broker mudaram.

## Iniciar e conferir

```powershell
docker compose config --quiet
docker compose up -d --build
docker compose ps
docker compose logs --tail 100 frontend portal-results matricula-service notificacao rabbitmq
```

`config --quiet` valida o Compose sem imprimir o ambiente resolvido com as senhas.
A construção utiliza PHP 8.3/Apache e Composer 2. A imagem instala as extensões
`intl`, `mbstring`, `pdo_sqlite`, `sockets` e `zip`. O RabbitMQ utiliza a imagem
`4.3-management`; as políticas de retentativas foram configuradas para essa versão.

Na primeira inicialização, o frontend executa `composer install`, usando o lockfile.
Depois disso, reinstala quando a configuração das dependências muda. Aguarde o
frontend e o RabbitMQ ficarem `healthy`. O consumidor `portal-results` deve ficar
em execução e registrar `Acompanhando resultados de matrícula.` nos logs.

Acesse [o portal](http://localhost:8080/entrar) e
[o painel RabbitMQ](http://localhost:15672). Para conferir PHP e dependências:

```powershell
docker compose exec frontend php -v
docker compose exec frontend composer check-platform-reqs
```

## Classes no VS Code

O PHP utiliza a `vendor` de um volume Docker. Para o analisador do editor aberto
no host encontrar essas classes, copie as dependências após a instalação:

```powershell
docker compose cp frontend:/var/www/html/vendor/. ./frontend/vendor
```

A cópia local é ignorada pelo Git e serve ao editor. Se os diagnósticos persistirem,
execute **Developer: Reload Window** no VS Code. No WSL, copie para a pasta efetivamente
aberta naquela janela. Repita a cópia após atualizar dependências.

## Persistência e encerramento

```powershell
docker compose down
docker compose up -d
```

Esses comandos preservam os volumes de dependências, runtime/SQLite e RabbitMQ.
Não utilize `down -v` para atualizar o código: ele apaga esses dados.

Se o Docker não conectar, verifique o daemon. Se houver conflito de portas, confira
os serviços já iniciados. Se o frontend não ficar saudável, consulte os logs de
instalação e de PHP. Para falhas de mensagens, siga [os testes e diagnósticos](testes.md).
