# Serviço Acadêmico (C#)

Dono do catálogo acadêmico e das regras de matrícula. Faz três papéis:

- **API HTTP** consultada pelo Portal para listar disciplinas, turmas e vagas. É a
  parte síncrona do sistema (seção 1.2 do documento: a listagem das turmas continua
  síncrona; só a efetivação da matrícula passa pela mensageria);
- **consumidor** da fila `matricula.solicitacoes`: aplica as regras acadêmicas e
  grava a matrícula;
- **produtor** do resultado em `matricula.efetivada` ou `matricula.rejeitada`.

É uma aplicação ASP.NET Core em MVC (controllers) com o consumidor RabbitMQ rodando como
`BackgroundService` no mesmo processo.

Veja o [README do projeto](../../README.md) para a visão geral e os contratos das
mensagens.

## Como rodar

Junto com o resto do sistema:

```powershell
docker compose up -d --build matricula-service
docker compose logs -f matricula-service
```

A API fica em <http://localhost:5080> e a especificação OpenAPI em
<http://localhost:5080/openapi/v1.json>.

Fora do Docker, com o .NET 10 SDK instalado e o broker e o Redis no ar:

```powershell
cd backend/MatriculaService
$env:RABBITMQ_PASSWORD = '<senha do academico no .env>'
$env:REDIS_PASSWORD = '<REDIS_PASSWORD do .env>'
dotnet run
```

Sem Docker, a API escuta em `http://localhost:5080`, o broker e o Redis são
procurados em `localhost` e o banco é criado em `data/academico.db`. Dentro do
Compose, as variáveis de ambiente sobrepõem o `appsettings.json`.

## API

Consultas, abertas:

| Método e rota | Retorno |
|---|---|
| `GET /api/disciplinas` | Todas as disciplinas, com créditos, área e pré-requisitos |
| `GET /api/disciplinas/{codigo}?semestre=2026/2` | Uma disciplina e as turmas dela no semestre (`404` se não existir) |
| `GET /api/turmas?semestre=2026/2` | Turmas do semestre, com horário, vagas e vagas disponíveis |
| `GET /api/turmas/{disciplina}/{turma}?semestre=2026/2` | Uma turma (`404` se não existir) |
| `GET /api/alunos/{matricula}` | Histórico e pendência financeira do aluno (`404` se não existir) |
| `GET /health` | `{"status":"ok"}` |

Escrita, usada pela [carga de dados](../../scripts/carga/carregar.py). Exige o
cabeçalho `X-Admin-Token` igual ao `ADMIN_API_TOKEN` do `.env`; sem ele, `401`. Todas
são idempotentes: criam na primeira vez (`201`) e atualizam nas seguintes (`200`).

| Método e rota | Corpo |
|---|---|
| `PUT /api/disciplinas/{codigo}` | `{"nome", "creditos", "area", "preRequisitos": []}` |
| `PUT /api/turmas/{disciplina}/{turma}` | `{"semestre", "diaSemana", "horaInicio", "horaFim", "vagas", "ocupadas"}`, com horas em `HH:mm` e `diaSemana` em inglês (`Monday`). `ocupadas` só vale na criação |
| `PUT /api/alunos/{matricula}` | `{"pendenciaFinanceira", "historico": []}`. O aluno precisa existir no Serviço de Usuários, de onde vêm nome e curso |

Erros de regra voltam como `400`/`404`/`503` com `{"mensagem": "..."}`.

Sem `semestre`, as consultas usam `2026/2`. Exemplo de turma:

```json
{
  "disciplina": "CCP0031",
  "nome": "Sistemas Distribuídos",
  "turma": "A",
  "semestre": "2026/2",
  "creditos": 4,
  "area": "Computação",
  "preRequisitos": ["CCP0021"],
  "diaSemana": "Monday",
  "horaInicio": "18:00",
  "horaFim": "20:00",
  "vagas": 10,
  "ocupadas": 8,
  "vagasDisponiveis": 2,
  "chave": "CCP0031:A"
}
```

`chave` é o valor que o Portal usa no formulário. As vagas exibidas são
informativas: quem decide se há vaga é a regra `SEM_VAGA`, aplicada no consumo da
mensagem.

## Persistência: SQLite e Redis

| Onde | O que guarda | Papel |
|---|---|---|
| **SQLite** (`/app/data/academico.db`, volume `matricula_data`) | Disciplinas, pré-requisitos, turmas e vagas ocupadas, alunos e histórico, matrículas, protocolos processados | Fonte da verdade |
| **Redis** (banco `0`) | `academico:disciplinas`, `academico:turmas:{semestre}` (JSON) e `academico:vagas:{semestre}` (hash `CCP0031:A` → ocupadas) | Cópia de leitura para a API |

O banco é criado vazio na primeira subida (`EnsureCreated`, sem migrations); os dados
chegam pela carga de `dados/academico.yml`. Nas subidas seguintes ele já existe e só
o cache é reconstruído. Mudou uma entidade? Apague o volume com `docker compose down -v`
para o banco ser recriado.

O cache do Redis:

- é reconstruído do SQLite em toda subida;
- tem as vagas atualizadas logo depois que cada matrícula é gravada no SQLite. As
  vagas ficam num hash separado, então a matrícula atualiza só um campo e não
  reescreve o catálogo;
- tem TTL de `REDIS_CACHE_TTL_SEGUNDOS` (padrão 600 s); quando expira, a próxima
  consulta recarrega do SQLite;
- é opcional. Com o Redis fora do ar, a API responde direto do SQLite e as
  matrículas continuam sendo processadas. Quando ele volta, o cache inteiro é
  reconstruído, porque as vagas mudaram enquanto ele esteve fora.

A regra de vaga **nunca** usa o Redis: ela lê e grava a turma no SQLite, na mesma
transação da matrícula.

## Regras de matrícula

Aplicadas **disciplina por disciplina**, nesta ordem. A primeira que falhar
determina o motivo da recusa:

| # | Regra | Motivo |
|---|---|---|
| 0 | Aluno com pendência financeira | `PENDENCIA_FINANCEIRA`: recusa a solicitação inteira |
| 1 | Disciplina ou turma não oferecida no semestre | `TURMA_INEXISTENTE` |
| 2 | Já matriculado nessa disciplina no semestre | `DISCIPLINA_REPETIDA` |
| 3 | Pré-requisito ausente no histórico | `PRE_REQUISITO_PENDENTE` |
| 4 | Horário conflita com outra disciplina já aceita | `CHOQUE_HORARIO` |
| 5 | Turma sem vaga | `SEM_VAGA` |

Aceitou pelo menos uma disciplina → `matricula.efetivada`. Nenhuma →
`matricula.rejeitada`. A ordem importa: `CCP0040` falha por pré-requisito antes
de ser testada contra o horário, mesmo chocando com `CCP0031 A`.

O catálogo é deste serviço: o Portal só oferece as turmas que a API devolve, e uma
turma desconhecida que chegue por mensagem é recusada com `TURMA_INEXISTENTE`.

### Alunos novos

A identidade do aluno é do [Serviço de Usuários](../UsuarioService/README.md).
Quando chega a primeira solicitação de uma matrícula que este serviço não conhece,
ele consulta `GET /api/usuarios/{matricula}` lá e cria o registro acadêmico, sem
histórico e sem pendência, na mesma transação da matrícula:

| Resposta do Serviço de Usuários | O que acontece com a mensagem |
|---|---|
| `200` | O aluno é criado e as regras são aplicadas normalmente |
| `404` | Mensagem inválida: `reject` sem requeue, vai para a `matricula.dlq` |
| Fora do ar ou erro | Falha transitória: `reject` com requeue, o broker tenta de novo (5, 10 e 15 s) |

Sem histórico, um aluno novo só consegue disciplinas sem pré-requisito
(`CCP0021`, `MAT0030`, `CCP0028` e `HUM0012`). Para testar o limite de vagas, cadastre
vários alunos no portal e peça a mesma turma.

## Dados de demonstração

Nada é cadastrado pelo código: o banco nasce vazio. Disciplinas, turmas e a situação
acadêmica dos alunos ficam em [`dados/academico.yml`](../../dados/academico.yml), e o
`./scripts/subir.ps1` os envia para a API ao final, pela
[carga de dados](../../scripts/carga/carregar.py). Os alunos citados ali precisam
existir no Serviço de Usuários ([`dados/usuarios.yml`](../../dados/usuarios.yml),
usuário = matrícula, senha `matricula123`); os cadastrados pelo portal entram aqui
na primeira solicitação.

Editou o YAML? Rode a carga de novo (`docker compose --profile carga run --rm carga`):
o que já existe é atualizado. As vagas ocupadas de uma turma só são definidas na
criação dela, para a carga não desfazer as matrículas já feitas.

O conteúdo atual:

| Aluno | Matrícula | Situação |
|---|---|---|
| Ana Souza | `2021000123` | Regular. Histórico: `CCP0021`, `MAT0030` |
| Bruno Lima | `2021000999` | Pendência financeira: tudo é recusado |
| Carla Dias | `2022000777` | Calouro sem histórico: recusado por pré-requisito |

| Disciplina | Área · créditos | Pré-requisito | Turmas (ocupadas de 10) |
|---|---|---|---|
| `CCP0021` Redes de Computadores | Computação · 4 | — | A · 0 · qua 19:00–21:00 |
| `MAT0030` Cálculo A | Matemática · 4 | — | A · 0 · qua 19:00–21:00 |
| `CCP0031` Sistemas Distribuídos | Computação · 4 | `CCP0021` | A · 8 · seg 18:00–20:00 · · B · **10 (lotada)** · ter 18:00–20:00 |
| `MAT0045` Cálculo B | Matemática · 4 | `MAT0030` | A · 5 · seg 20:00–22:00 · · B · **10 (lotada)** · ter 20:00–22:00 |
| `CCP0040` Compiladores | Computação · 4 | `CCP0031` | A · 0 · seg 18:00–20:00 |
| `CCP0028` Banco de Dados II | Computação · 4 | — | A · 3 · qui 19:00–22:00 |
| `HUM0012` Ética e Cidadania | Formação geral · 2 | — | A · 0 · sex 18:00–20:00 |

Todos os horários são em horas cheias, de segunda a sexta entre 18:00 e 22:00: é a
grade semanal que o portal desenha. Uma turma fora disso (sábado, outro horário ou
sem horário) aparece no portal numa lista à parte, abaixo da grade.

`CCP0021 A` e `MAT0030 A` ocupam o mesmo horário de propósito, para demonstrar o
`CHOQUE_HORARIO`. O portal não deixa pedir as duas juntas; o choque aparece quando
uma é pedida depois que a outra já foi efetivada, porque a regra compara com toda a
grade do aluno no semestre.

Cada turma tem a própria capacidade (`vagas` no YAML); as de demonstração têm 10.

## Mensageria

| Comportamento | Onde |
|---|---|
| Ack manual, só depois de gravar | [`Mensageria/ConsumidorSolicitacoes.cs`](Mensageria/ConsumidorSolicitacoes.cs) |
| `BasicRejectAsync`, nunca `nack` | idem |
| Publisher confirms + `mandatory` com `BasicReturnAsync` | [`Mensageria/PublicadorEventos.cs`](Mensageria/PublicadorEventos.cs) |
| Reconexão automática | [`Configuracao/RabbitMqConnection.cs`](Configuracao/RabbitMqConnection.cs) |
| Nomes de exchanges e routing keys (só constantes) | [`Mensageria/Topologia.cs`](Mensageria/Topologia.cs) |

Nada de exchange ou fila é declarado no código: o usuário `academico` tem
`configure: "^$"` e receberia `403`.

`ConsumerDispatchConcurrency = 1` processa uma mensagem por vez, para que a
contagem de vagas não sofra corrida dentro da instância.

**Idempotência** pela tabela `ProtocolosProcessados`: o protocolo, o resultado
serializado e a routing key são gravados na mesma transação da matrícula. Se a
mesma mensagem voltar, o resultado original é republicado sem reprocessar nada.

### Formato da data

`efetivadoEm` é serializado por `DataHoraOffsetConverter` como
`yyyy-MM-ddTHH:mm:sszzz`, **sem fração de segundo**. O padrão do .NET
(`2026-09-23T19:04:13.1813308+00:00`) não passa na validação do consumidor PHP e
a mensagem iria direto para a DLQ.

O container define `TZ=America/Sao_Paulo` para o offset sair como `-03:00`.

## Configuração

Variáveis de ambiente, definidas no `docker-compose.yml`:

| Variável | Padrão |
|---|---|
| `RABBITMQ_HOST` | `localhost` (`rabbitmq` no Compose) |
| `RABBITMQ_PORT` | `5672` |
| `RABBITMQ_VHOST` | `matricula` |
| `RABBITMQ_USER` | `academico` |
| `RABBITMQ_PASSWORD` | obrigatória |
| `RABBITMQ_PREFETCH` | `10` |
| `REDIS_HOST` | `localhost` (`redis` no Compose) |
| `REDIS_PORT` | `6379` |
| `REDIS_PASSWORD` | `REDIS_PASSWORD` do `.env` |
| `REDIS_DATABASE` | `0` |
| `REDIS_CACHE_TTL_SEGUNDOS` | `600` |
| `USUARIOS_API_URL` | `http://localhost:5081` (`http://usuario-service:8080` no Compose) |
| `ADMIN_TOKEN` | vazio, o que desliga os `PUT` (no Compose, o `ADMIN_API_TOKEN` do `.env`) |
| `ConnectionStrings__Academico` | `Data Source=data/academico.db` (`/app/data/academico.db` no Compose) |
| `TZ` | `America/Sao_Paulo` |

No Compose a API escuta na porta `8080` do container, publicada em
`127.0.0.1:5080`. O portal a acessa pela rede interna em `http://matricula-service:8080`.

## Estrutura

A API segue o padrão MVC do ASP.NET Core para Web APIs: os **controllers** recebem a
requisição e devolvem o HTTP, os **serviços** têm as regras e os **models** são os
contratos em JSON (numa API, a "view" é a própria resposta JSON). O consumidor
RabbitMQ não passa por controllers: ele chama o `ProcessadorMatricula` direto.

| Caminho | Responsabilidade |
|---|---|
| `Program.cs` | Host web, injeção de dependência, `AddControllers` e serviços em segundo plano |
| `Controllers/` | `DisciplinasController`, `TurmasController`, `AlunosController` e `HealthController` |
| `Models/` | Contratos da API (`TurmaCatalogo`, `DisciplinaRequest`, `AlunoAcademico`, ...) e do Serviço de Usuários |
| `Servicos/` | `CatalogoAcademico` (leitura com cache no Redis), `CadastroAcademico` (escrita do catálogo e dos alunos) e `UsuariosClient` (HTTP do Serviço de Usuários) |
| `Configuracao/` | Opções e conexões com o broker e o Redis; `TokenAdmin`, que protege os `PUT` |
| `Dados/` | `DbContext` do SQLite e `InicializadorBanco`, que cria o banco vazio |
| `Dominio/` | Entidades e as regras de matrícula (`ProcessadorMatricula`) |
| `Mensageria/` | Consumidor, publicador, contratos das mensagens e constantes de topologia |

## Verificar

```powershell
dotnet build backend/MatriculaService
curl http://localhost:5080/api/turmas
```

O comportamento de ponta a ponta é verificado pelo
[`scripts/testar.ps1`](../../scripts/testar.ps1) na raiz do repositório.
