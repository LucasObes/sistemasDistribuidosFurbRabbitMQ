# Serviço Acadêmico (C#)

Consumidor **e** produtor. Lê as solicitações de matrícula da fila
`matricula.solicitacoes`, aplica as regras acadêmicas e publica o resultado em
`matricula.efetivada` ou `matricula.rejeitada`.

É um Worker Service do .NET — **não expõe nenhuma porta HTTP**. Toda a entrada e
saída passa pelo RabbitMQ.

Veja o [README do projeto](../../README.md) para a visão geral e os contratos das
mensagens.

## Como rodar

Junto com o resto do sistema:

```powershell
docker compose up -d --build matricula-service
docker compose logs -f matricula-service
```

Fora do Docker, com o .NET 10 SDK instalado e o broker no ar:

```powershell
cd backend/MatriculaService
$env:RABBITMQ_PASSWORD = '<senha do academico no .env>'
dotnet run
```

Sem Docker o host padrão é `localhost`; dentro do Compose a variável
`RABBITMQ_HOST=rabbitmq` sobrepõe o `appsettings.json`.

## Regras de matrícula

Aplicadas **disciplina por disciplina**, nesta ordem. A primeira que falhar
determina o motivo da recusa:

| # | Regra | Motivo |
|---|---|---|
| 0 | Aluno com pendência financeira | `PENDENCIA_FINANCEIRA` — recusa a solicitação inteira |
| 1 | Já matriculado nessa disciplina no semestre | `DISCIPLINA_REPETIDA` |
| 2 | Pré-requisito ausente no histórico | `PRE_REQUISITO_PENDENTE` |
| 3 | Horário conflita com outra disciplina já aceita | `CHOQUE_HORARIO` |
| 4 | Turma sem vaga | `SEM_VAGA` |

Aceitou pelo menos uma disciplina → `matricula.efetivada`. Nenhuma →
`matricula.rejeitada`. A ordem importa: `CCP0040` falha por pré-requisito antes
de ser testada contra o horário, mesmo chocando com `CCP0031 A`.

### Turmas desconhecidas

O catálogo oficial é do Portal. Quando chega uma disciplina ou turma que o serviço
não conhece, ele **cria** o registro em vez de recusar. A turma nasce com
`Turma.VagasPorTurma` vagas e sem horário — e turma sem horário nunca gera choque,
porque não há informação para comparar.

O catálogo interno de [`Dados/DadosIniciais.cs`](Dados/DadosIniciais.cs) é
complementar: guarda o que a mensagem não traz, ou seja, pré-requisitos e horários.

## Dados de demonstração

Banco **in-memory**: recriado do zero a cada inicialização.

| Aluno | Matrícula | Situação |
|---|---|---|
| Ana Souza | `2021000123` | Regular. Histórico: `CCP0021`, `MAT0030`. É o aluno do portal |
| Bruno Lima | `2021000999` | Pendência financeira — tudo é recusado |
| Carla Dias | `2022000777` | Calouro sem histórico — recusado por pré-requisito |

| Disciplina | Pré-requisito | Turmas (ocupadas de 10) |
|---|---|---|
| `CCP0021` Redes de Computadores | — | A · 0 · qua 19:00–20:40 |
| `MAT0030` Cálculo A | — | A · 0 · qua 19:00–20:40 |
| `CCP0031` Sistemas Distribuídos | `CCP0021` | A · 8 · seg 19:00 · · B · **10 (lotada)** · ter 19:00 |
| `MAT0045` Cálculo B | `MAT0030` | A · 5 · seg 20:50 · · B · **10 (lotada)** · ter 20:50 |
| `CCP0040` Compiladores | `CCP0031` | A · 0 · seg 19:00–20:40 |

`CCP0021 A` e `MAT0030 A` ocupam o mesmo horário de propósito: pedir as duas na
mesma solicitação demonstra o `CHOQUE_HORARIO`.

O limite de 10 vagas é a constante `Turma.VagasPorTurma` em
[`Dominio/Entidades.cs`](Dominio/Entidades.cs) e vale para toda turma, inclusive
as criadas em tempo de execução.

## Mensageria

| Comportamento | Onde |
|---|---|
| Ack manual, só depois de gravar | [`Mensageria/ConsumidorSolicitacoes.cs`](Mensageria/ConsumidorSolicitacoes.cs) |
| `BasicRejectAsync` — nunca `nack` | idem |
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
| `RABBITMQ_PASSWORD` | — obrigatória |
| `RABBITMQ_PREFETCH` | `10` |
| `TZ` | `America/Sao_Paulo` |

## Estrutura

| Caminho | Responsabilidade |
|---|---|
| `Program.cs` | Host, injeção de dependência e registro dos serviços |
| `Configuracao/` | Opções e conexão com o broker |
| `Dados/` | `DbContext` e carga inicial |
| `Dominio/` | Entidades e as regras de matrícula |
| `Mensageria/` | Consumidor, publicador, contratos e constantes de topologia |

## Verificar

```powershell
dotnet build backend/MatriculaService
```

O comportamento de ponta a ponta é verificado pelo
[`scripts/testar.ps1`](../../scripts/testar.ps1) na raiz do repositório.