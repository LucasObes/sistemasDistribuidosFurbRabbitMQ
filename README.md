# Sistema de Matrícula Acadêmica com RabbitMQ

Trabalho prático de **Sistemas Distribuídos** — FURB, Prof. Gabriel Castellani.

Três serviços em três linguagens diferentes trocam mensagens por um broker RabbitMQ.
A efetivação da matrícula é assíncrona: o aluno monta a grade no portal, recebe um
protocolo em milissegundos e o resto acontece em segundo plano. Só as consultas
rápidas são síncronas, como prevê o documento: o portal busca disciplinas, turmas e
vagas na API HTTP do Serviço Acadêmico, que é o dono desses dados, e faz cadastro e
login na API do Serviço de Usuários.

| Integrante | Responsabilidade |
|---|---|
| Jonathan Luiz Dalle Court | Cenário, documentação e apresentação |
| Lucas P. Obes | Portal de Matrícula (PHP) — produtor |
| Rafael Setter | Serviço Acadêmico (C#) — consumidor e produtor |
| Vitor L. M. Ludvig | Serviço de Notificação (Java) e configuração do RabbitMQ |

---

## Rodar o projeto

**Só é preciso ter o Docker.** PHP, .NET, Java, Composer, Maven, RabbitMQ e Redis rodam
todos dentro de containers; nada disso precisa estar instalado na sua máquina.

```powershell
git clone https://github.com/LucasObes/sistemasDistribuidosFurbRabbitMQ.git
cd sistemasDistribuidosFurbRabbitMQ
./scripts/subir.ps1
```

No Linux ou no WSL, use `./scripts/subir.sh`.

Se o Windows recusar o script com *"não pode ser carregado porque a execução de
scripts foi desabilitada"*, libere para o seu usuário — uma vez só:

```powershell
Set-ExecutionPolicy -Scope CurrentUser RemoteSigned
```

O script cria o `.env` com senhas aleatórias na primeira execução, constrói as
imagens, sobe tudo, espera ficar pronto e carrega os dados de demonstração (veja
abaixo). A primeira vez leva alguns minutos (compila C#, Java e instala as
dependências PHP); as seguintes levam segundos.

Se preferir fazer à mão, é o equivalente a:

```powershell
Copy-Item .env.example .env   # e preencher as seis senhas e o ADMIN_API_TOKEN
docker compose up -d --build
docker compose --profile carga run --rm carga
```

### Dados de demonstração

Os bancos nascem vazios: nenhum aluno, disciplina ou turma é cadastrado pelo código.
Os dados ficam em dois arquivos YAML, que o `subir` envia para as APIs no final:

| Arquivo | Conteúdo | Vai para |
|---|---|---|
| [`dados/usuarios.yml`](dados/usuarios.yml) | Usuário, senha, e-mail e matrícula dos alunos | Serviço de Usuários |
| [`dados/academico.yml`](dados/academico.yml) | Disciplinas, turmas (horário e vagas) e a situação acadêmica dos alunos (histórico, pendência financeira) | Serviço Acadêmico |

Quem envia é o [`scripts/carga/carregar.py`](scripts/carga/carregar.py), que roda num
container: lê os dois arquivos e chama os `PUT` das APIs com o token
`ADMIN_API_TOKEN` do `.env`. A carga é idempotente: o que não existe é criado e o
que já existe é atualizado, então pode rodar quantas vezes quiser. Mexeu no YAML?

```powershell
docker compose --profile carga run --rm carga
```

Os arquivos têm comentários explicando cada campo. Remover algo do YAML não apaga
do banco; para recomeçar do zero, `./scripts/subir.ps1 -Recriar`. Para subir sem
carregar, `./scripts/subir.ps1 -SemCarga`.

### O que abrir

| Endereço | O que é |
|---|---|
| <http://localhost:8080> | **Portal de Matrícula** — entre com usuário `2021000123` / senha `matricula123`, ou crie uma conta em <http://localhost:8080/cadastro> |
| <http://localhost:5080/api/turmas> | API do Serviço Acadêmico: turmas e vagas do semestre ([OpenAPI](http://localhost:5080/openapi/v1.json)) |
| <http://localhost:5081/openapi/v1.json> | API do Serviço de Usuários: cadastro, login e dados do aluno |
| <http://localhost:15672> | Painel do RabbitMQ — usuário `admin`, senha do `.env` |
| <http://localhost:8025> | Caixa de entrada dos e-mails enviados pelo Serviço de Notificação |

Submeta uma matrícula no portal e acompanhe a mensagem atravessando os três
serviços:

```powershell
docker compose logs -f matricula-service notificacao portal-results
```

### Parar e recomeçar

```powershell
docker compose stop          # para tudo, preserva filas e protocolos
docker compose up -d         # volta do ponto em que parou
docker compose down -v       # apaga tudo e volta ao estado inicial
```

Mexeu no `.env`? Rode `docker compose up -d`. O `restart` **não** serve: ele
reinicia o processo com as variáveis antigas, que ficam congeladas no container.

---

## Arquitetura

```
                        ┌──────────────────────────┐
   aluno ──HTTP──▶      │   Portal de Matrícula    │
                        │       PHP / Yii2         │
                        └────────────┬─────────────┘
                                     │ publica matricula.solicitada
                                     ▼
                     ╔═══════════════════════════════╗
                     ║  exchange matricula.eventos   ║
                     ║           (topic)             ║
                     ╚═══╤═══════════════════════╤═══╝
                         │                       │
         matricula.      │                       │  matricula.efetivada
         solicitada      │                       │  matricula.rejeitada
                         ▼                       ├──────────────┬──────────────┐
            ┌─────────────────────────┐          │              │              │
            │    Serviço Acadêmico    │          ▼              ▼              ▼
            │          C#             │   ┌────────────┐ ┌────────────┐ ┌────────────┐
            │  aplica as regras e     │   │ notifica-  │ │  portal.   │ │ (futuros   │
            │  grava no SQLite        │   │   ções     │ │ resultados │ │ consumi-   │
            └────────────┬────────────┘   └─────┬──────┘ └─────┬──────┘ │  dores)    │
                         │                      │              │        └────────────┘
                         └──publica o resultado─┘              │
                                                ▼              ▼
                                   ┌─────────────────────┐  ┌──────────────┐
                                   │ Serviço de Notifi-  │  │ Portal grava │
                                   │   cação  (Java)     │  │ o resultado  │
                                   │   envia o e-mail    │  │  no Redis    │
                                   └─────────────────────┘  └──────────────┘

   falhou 3 vezes ──▶ matricula.dlx (fanout) ──▶ matricula.dlq
```

Fora da mensageria, só as consultas rápidas, que são síncronas:

```
   Portal ──GET /api/turmas──▶ API do Serviço Acadêmico (C#) ──▶ Redis (cache)
                                                              └─▶ SQLite (se o cache faltar)
   Portal ──cadastro e login──▶ API do Serviço de Usuários (C#) ──▶ SQLite
   Serviço Acadêmico ──GET /api/usuarios/{matricula}──▶ Serviço de Usuários
                       (só na primeira solicitação de um aluno novo)
   Portal ──protocolos e resultados──▶ Redis (banco 1)
```

A API do catálogo e o consumidor da fila são o mesmo processo C#. O Serviço de
Usuários é um microsserviço à parte, só HTTP.

### Serviços

| Serviço | Linguagem | Papel | Detalhes |
|---|---|---|---|
| `frontend` | PHP 8.3 / Yii2 | Produtor; consulta o catálogo e os usuários nas APIs | [frontend/README.md](frontend/README.md) |
| `portal-results` | PHP 8.3 | Consumidor (projeta o resultado no portal) | idem |
| `matricula-service` | C# / .NET 10 | API do catálogo, consumidor **e** produtor | [backend/MatriculaService/README.md](backend/MatriculaService/README.md) |
| `usuario-service` | C# / .NET 10 | API de cadastro, login e dados do aluno | [backend/UsuarioService/README.md](backend/UsuarioService/README.md) |
| `notificacao` | Java 21 | Consumidor (envia o e-mail) | [notificacao/README.md](notificacao/README.md) |
| `rabbitmq` | — | Broker | [rabbitmq/](rabbitmq/) |
| `redis` | — | Cache do catálogo do C# (banco 0) e solicitações do portal (banco 1) | — |
| `mailpit` | — | SMTP de mentira, para ver os e-mails | — |

### Onde ficam os dados

| Dado | Dono | Armazenamento |
|---|---|---|
| Usuário, senha (hash), e-mail e número de matrícula | Serviço de Usuários | SQLite (volume `usuario_data`) |
| Disciplinas, turmas, vagas, registro acadêmico do aluno, matrículas e protocolos processados | Serviço Acadêmico | SQLite (volume `matricula_data`), com cópia de leitura do catálogo e das vagas no Redis |
| Protocolos do portal, situação e resultado exibido ao aluno | Portal | Redis, banco 1 (volume `redis_data`, com AOF) |

O portal não guarda catálogo nenhum: a cada abertura da tela ele pergunta à API
quais turmas existem e quantas vagas restam. A vaga só é garantida no
processamento da mensagem, pela regra `SEM_VAGA`.

O Serviço Acadêmico faz os dois papéis: consome a solicitação e publica o
resultado. Assim os dois consumidores nunca conversam entre si — tudo passa pelo
broker.

### Topologia

| Exchange | Routing key | Fila de destino |
|---|---|---|
| `matricula.eventos` (topic) | `matricula.solicitada` | `matricula.solicitacoes` |
| `matricula.eventos` (topic) | `matricula.efetivada`, `matricula.rejeitada` | `matricula.notificacoes` |
| `matricula.eventos` (topic) | `matricula.efetivada`, `matricula.rejeitada` | `matricula.portal.resultados` |
| `matricula.dlx` (fanout) | — | `matricula.dlq` |

Exchanges duráveis e filas quorum, declaradas em
[`rabbitmq/definitions.json`](rabbitmq/definitions.json) e importadas quando o
broker sobe. A policy `tentativas-matricula` aplica `delivery-limit: 3`, espera
progressiva entre as tentativas e o encaminhamento para a DLQ.

Usamos `topic` em vez de `direct` porque um consumidor futuro (auditoria, por
exemplo) pode se vincular ao padrão `matricula.#` e receber todos os eventos sem
que nada mude no Portal ou nos outros consumidores.

### Usuários do broker

| Serviço | Usuário | Senha (`.env`) | Publica | Consome |
|---|---|---|---|---|
| Portal | `portal` | `RABBITMQ_PORTAL_PASSWORD` | `matricula.solicitada` | — |
| Acadêmico | `academico` | `RABBITMQ_ACADEMICO_PASSWORD` | `matricula.efetivada`, `matricula.rejeitada` | `matricula.solicitacoes` |
| Notificação | `notificacao` | `RABBITMQ_NOTIFICACAO_PASSWORD` | — | `matricula.notificacoes` |
| Portal (resultados) | `portal-resultados` | `RABBITMQ_RESULTADOS_PASSWORD` | — | `matricula.portal.resultados` |
| Administração | `admin` | `RABBITMQ_ADMIN_PASSWORD` | — | — |

Cada usuário só pode o que está na tabela; qualquer outra ação é recusada com
`403 ACCESS_REFUSED`. O usuário `guest` não existe e o vhost padrão `/` também não
— tudo vive no vhost `matricula`.

---

## Contratos das mensagens

JSON em todas, publicadas com `delivery_mode = 2` (gravadas em disco),
`content_type: application/json` e o protocolo em `message_id`.

`matricula.solicitada`, publicada pelo Portal:

```json
{
  "protocolo": "MAT-2026-2-000184",
  "semestre": "2026/2",
  "aluno": { "matricula": "2021000123", "curso": "CCO", "email": "aluno@example.com" },
  "disciplinas": [
    { "codigo": "CCP0031", "turma": "A" },
    { "codigo": "MAT0045", "turma": "B" }
  ],
  "solicitadoEm": "2026-09-23T19:04:11-03:00"
}
```

`matricula.efetivada`, publicada pelo Serviço Acadêmico. A matrícula pode ser
parcial — algumas disciplinas aceitas e outras não:

```json
{
  "protocolo": "MAT-2026-2-000184",
  "semestre": "2026/2",
  "aluno": { "matricula": "2021000123", "email": "aluno@example.com" },
  "disciplinasEfetivadas": [ { "codigo": "CCP0031", "turma": "A" } ],
  "disciplinasRecusadas": [
    { "codigo": "MAT0045", "turma": "B", "motivo": "SEM_VAGA" }
  ],
  "efetivadoEm": "2026-09-23T19:04:13-03:00"
}
```

`matricula.rejeitada` tem o mesmo formato e é usada quando **nenhuma** disciplina
pôde ser efetivada. Motivos possíveis: `SEM_VAGA`, `PRE_REQUISITO_PENDENTE`,
`CHOQUE_HORARIO`, `DISCIPLINA_REPETIDA`, `PENDENCIA_FINANCEIRA` e
`TURMA_INEXISTENTE` (turma fora do catálogo do semestre).

O campo `efetivadoEm` sai sem fração de segundo (`2026-09-23T19:04:13-03:00`),
exatamente como o documento especifica.

---

## Regras para o código

Valem para os três serviços:

1. **Não declarar exchanges nem filas no código.** Elas já existem e os usuários
   não têm permissão de configuração.
2. Publicar com **publisher confirms**, `delivery_mode = 2`,
   `content_type: application/json` e o protocolo em `message_id`.
3. Consumir com **ack manual** e prefetch. Confirmar só depois de processar.
4. Em caso de erro, usar `basic.reject` — **nunca** `basic.nack`:
   - erro transitório: `requeue = true`, o broker tenta de novo;
   - erro permanente: `requeue = false`, vai direto para a `matricula.dlq`.

   No RabbitMQ 4.3 o `nack` não incrementa o contador de entregas, então a
   mensagem nunca chegaria na DLQ.
5. Ler host, porta, vhost, usuário e senha de variáveis de ambiente
   (`RABBITMQ_HOST`, `RABBITMQ_PORT`, `RABBITMQ_VHOST`, `RABBITMQ_USER`,
   `RABBITMQ_PASSWORD`), nunca do código.
6. Manter **idempotência**: a mesma mensagem pode ser entregue mais de uma vez,
   e o protocolo é a chave para reconhecer a repetição.

---

## Testar

```powershell
./scripts/testar.ps1
```

Roda as verificações dos três serviços e um teste de ponta a ponta que publica uma
matrícula e confere o resultado e o e-mail. No Linux ou WSL, `./scripts/testar.sh`.

### Cenários para a demonstração

Todos pelo portal, com o aluno `2021000123`. A tela de matrícula é uma grade
semanal (segunda a sexta, 18:00 às 22:00); escolher uma turma bloqueia na hora as
que chocam com ela no mesmo dia e as outras turmas da mesma disciplina.

| Selecionar no portal | Resultado | Por quê |
|---|---|---|
| `CCP0031` turma A | **Efetivada** | Ana já cursou o pré-requisito `CCP0021` e a turma tem vaga |
| `MAT0045` turma B | **Rejeitada** · `SEM_VAGA` | A turma nasce com as 10 vagas ocupadas |
| `CCP0040` turma A | **Rejeitada** · `PRE_REQUISITO_PENDENTE` | Exige `CCP0031`, que ela ainda não cursou |
| `CCP0031 A` + `MAT0045 B` | **Parcial** | Uma aceita, outra sem vaga |
| `CCP0031 A` + `CCP0040 A` | Bloqueado na tela | As duas são na segunda, 18:00–20:00 |
| `CCP0021 A` e, numa segunda solicitação, `MAT0030 A` | **Rejeitada** · `CHOQUE_HORARIO` | As duas são na quarta, 19:00–21:00; a segunda choca com a primeira, já efetivada |
| `HUM0012` turma A | **Efetivada** | Sem pré-requisito e com vaga |
| `CCP0031 A` de novo | **Rejeitada** · `DISCIPLINA_REPETIDA` | Já matriculada neste semestre |

As vagas exibidas no portal vêm da API e diminuem a cada matrícula efetivada. Em
**Minhas solicitações**, o botão **Ver turmas** de cada protocolo mostra quais
turmas foram efetivadas, quais foram recusadas (com o motivo) e quais ainda
aguardam análise.

Com outros alunos:

| Cenário | Como provocar |
|---|---|
| `PENDENCIA_FINANCEIRA` | Entrar com o usuário `2021000999` (mesma senha) e pedir qualquer turma |
| `PRE_REQUISITO_PENDENTE` | Entrar com `2022000777`, ou com um aluno recém-cadastrado, e pedir `CCP0031 A` |
| **Limite de vagas** | Cadastrar alunos em <http://localhost:8080/cadastro> (cada um num navegador anônimo, ou saindo e cadastrando o próximo) e pedir a mesma turma sem pré-requisito, como `CCP0028 A` (7 vagas livres). Quando as vagas acabam, os próximos recebem `SEM_VAGA` e o card mostra **Turma lotada** |

Dois cenários não cabem no portal, porque dependem de uma mensagem que o portal
não monta:

| Cenário | Como provocar |
|---|---|
| `TURMA_INEXISTENTE` | Publicar uma disciplina que não está no catálogo, como `XYZ0001 A` |
| Mensagem na DLQ | Publicar um corpo que não seja JSON válido, ou um `aluno.matricula` que não existe no Serviço de Usuários |

Use o painel do RabbitMQ em **Exchanges → `matricula.eventos`**, routing key
`matricula.solicitada`, com o JSON da seção de contratos. O
[README do Serviço Acadêmico](backend/MatriculaService/README.md) lista os alunos
e as turmas do catálogo.

### Tolerância a falhas

Pare o Serviço Acadêmico e envie algumas matrículas:

```powershell
docker compose stop matricula-service
# submeta no portal: o protocolo é devolvido normalmente
docker compose start matricula-service
```

As mensagens se acumulam na fila e são processadas quando o serviço volta — nada
se perde, e o aluno nem percebe. É o desacoplamento temporal na prática.

Com o Serviço Acadêmico fora, a API do catálogo também está fora. O portal então
mostra a última lista de turmas que recebeu da API (guardada no Redis dele) com um
aviso de que as vagas podem estar desatualizadas, e continua aceitando
solicitações. Para isso o portal precisa ter aberto a tela de matrícula ao menos
uma vez com o serviço no ar.

O Redis também pode cair sem parar as matrículas: a API passa a ler o catálogo
direto do SQLite e reconstrói o cache quando ele volta. O portal, porém, guarda
os protocolos no Redis e fica indisponível enquanto ele estiver fora.

Para ver o retry e a DLQ, derrube o servidor de e-mail:

```powershell
docker compose stop mailpit
```

O Java falha, devolve a mensagem, o broker espera e tenta de novo três vezes.
Depois disso, a mensagem vai para a `matricula.dlq`.

---

## Documentação

- [Pré-requisitos e primeira execução](docs/pre-requisitos.md) — Docker, `.env`,
  portas, Windows/WSL e configuração do editor.
- [Testes e diagnóstico](docs/testes.md) — verificações, mensagens e o que esperar
  em cada fila.
- [Integração RabbitMQ, C# e Java](docs/integracao-rabbitmq.md) — usuários,
  permissões, contratos e retentativas.
- [Desenvolvimento e organização](docs/desenvolvimento.md) — estrutura do portal,
  injeção de dependência e padrões de código.

Documentação de cada serviço:
[Portal PHP](frontend/README.md) ·
[Serviço Acadêmico C#](backend/MatriculaService/README.md) ·
[Serviço de Usuários C#](backend/UsuarioService/README.md) ·
[Serviço de Notificação Java](notificacao/README.md)

---

## Comandos do dia a dia

| Comando | Para quê |
|---|---|
| `docker compose ps` | Ver o estado dos serviços |
| `docker compose logs -f <serviço>` | Acompanhar um log |
| `docker compose up -d --build <serviço>` | Reconstruir um serviço depois de mexer no código |
| `docker compose restart portal-results` | Recarregar o consumidor PHP após editar classes |
| `docker compose exec rabbitmq rabbitmqctl list_queues -p matricula name messages consumers` | Contagem das filas |
| `curl http://localhost:5080/api/turmas` | Turmas e vagas vistas pelo Serviço Acadêmico |
| `docker compose --profile carga run --rm carga` | Recarregar `dados/usuarios.yml` e `dados/academico.yml` depois de editá-los |
| `docker compose down -v` | Zerar tudo: filas, SQLite do C# e Redis (obrigatório após mudar o `definitions.json` ou uma entidade do C#) |

## Quando algo dá errado

| Sintoma | O que fazer |
|---|---|
| `defina no .env` ao subir | Falta uma senha no `.env`. Rode `./scripts/subir.ps1`, que preenche as que estiverem vazias |
| `403 ACCESS_REFUSED` nos logs | A senha do `.env` não bate com a do broker. `docker compose down -v` e suba de novo |
| Porta 8080, 5080, 5081, 5672, 6379, 15672 ou 8025 ocupada | Outro projeto está usando. Pare-o ou mude a porta no `docker-compose.yml`. No Windows, confira se não há um RabbitMQ instalado como serviço (`Get-Service RabbitMQ`): ele ocupa 5672 e 15672 |
| "Usuário ou senha incorretos" com o aluno de demonstração | A senha vem de `dados/usuarios.yml` (padrão `matricula123`). Mudou o arquivo? Rode a carga: `docker compose --profile carga run --rm carga` |
| Portal sem turmas, ou login de demonstração inexistente | A carga não rodou ou falhou. Rode `docker compose --profile carga run --rm carga` e leia as mensagens: ela aponta o item e o motivo |
| "O serviço de login está indisponível" | `docker compose logs usuario-service` |
| O protocolo fica em **Em processamento** | O `matricula-service` está parado ou com erro: `docker compose logs matricula-service` |
| "Catálogo indisponível" no portal | A API do C# não respondeu e o portal ainda não tinha uma cópia: `docker compose logs matricula-service` |
| Nenhum e-mail no Mailpit | `docker compose logs notificacao`. Se o SMTP do `.env` estiver preenchido com credenciais erradas, o serviço nem sobe |
| Mensagens parando na `matricula.dlq` | Payload fora do contrato. Inspecione a fila no painel do RabbitMQ |
| Resultados rejeitados como `DISCIPLINA_REPETIDA` sem motivo | O banco do C# é persistente e acumula as matrículas. Para recomeçar: `docker compose down -v` (apaga também filas e protocolos do portal) |
| Erro de coluna ou tabela no log do C# depois de mudar uma entidade | O banco SQLite não tem migrations: `docker compose down -v` para recriá-lo |
| Turmas com horários antigos (19:00–20:40, sábado) ou fora da grade semanal | Rode a carga: ela atualiza os horários conforme `dados/academico.yml` |

Código PHP é montado por volume: editar reflete na hora. C# e Java são compilados
na imagem e exigem `up -d --build`.