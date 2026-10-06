# Serviço de Usuários (C#)

Dono da **identidade** do aluno: usuário, senha, e-mail e número de matrícula. É um
microsserviço separado do Serviço Acadêmico, que continua dono dos dados
acadêmicos (histórico, pendência financeira, matrículas e vagas). Os dois se ligam
pelo número de matrícula.

Só fala HTTP; não usa o RabbitMQ. Quem o consulta:

| Cliente | Para quê |
|---|---|
| Portal PHP | Tela de cadastro (`/cadastro`) e login |
| Serviço Acadêmico | Na primeira solicitação de um aluno novo, buscar os dados dele e criar o registro acadêmico |

Veja o [README do projeto](../../README.md) para a visão geral.

## Como rodar

```powershell
docker compose up -d --build usuario-service
docker compose logs -f usuario-service
```

A API fica em <http://localhost:5081> e a especificação OpenAPI em
<http://localhost:5081/openapi/v1.json>. Fora do Docker, com o .NET 10 SDK:

```powershell
cd backend/UsuarioService
dotnet run
```

Sem Docker, escuta em `http://localhost:5081` e cria o banco em `data/usuarios.db`.

## API

| Método e rota | Corpo | Respostas |
|---|---|---|
| `POST /api/usuarios` | `{"usuario", "senha", "email"}` | `201` com o aluno · `400` dado inválido · `409` usuário em uso |
| `POST /api/autenticacao` | `{"usuario", "senha"}` | `200` com o aluno · `401` usuário ou senha incorretos |
| `GET /api/usuarios/{matricula}` | — | `200` com o aluno · `404` |
| `PUT /api/usuarios/{matricula}` | `{"usuario", "senha", "email", "nome", "curso"}` | `201` criado · `200` atualizado · `400` · `401` sem token · `409` usuário em uso |
| `GET /health` | — | `{"status":"ok"}` |

O `PUT` é da [carga de dados](../../scripts/carga/carregar.py): cria ou atualiza o
aluno com a matrícula informada (o cadastro do Portal gera a matrícula sozinho).
Exige o cabeçalho `X-Admin-Token` igual ao `ADMIN_API_TOKEN` do `.env`.

Erros vêm como `{"mensagem": "..."}`, prontos para exibir ao aluno. O aluno
devolvido nunca inclui a senha nem o hash:

```json
{
  "matricula": "2026000004",
  "usuario": "maria.silva",
  "nome": "maria.silva",
  "email": "maria@example.com",
  "curso": "CCO",
  "criadoEm": "2026-10-06T12:01:24.4641671-03:00"
}
```

## Regras do cadastro

| Campo | Regra |
|---|---|
| `usuario` | 3 a 32 caracteres: letras, números, `.`, `-` ou `_`, começando por letra ou número. Gravado em minúsculas e único |
| `email` | Endereço válido, até 254 caracteres. Pode repetir entre alunos: facilita usar o mesmo e-mail nos testes |
| `senha` | 6 a 128 caracteres. Gravada só como hash PBKDF2 (`PasswordHasher` do ASP.NET Core Identity) |

A **matrícula** é gerada no cadastro: ano + sequência de 6 dígitos
(`2026000004`). O nome começa igual ao usuário e o curso é `CCO`.

O login ignora maiúsculas no usuário. Usuário inexistente e senha errada levam o
mesmo tempo e devolvem o mesmo `401`, para a resposta não revelar quais usuários
existem.

## Dados de demonstração

Nada é cadastrado pelo código: o banco nasce vazio. Os alunos de demonstração ficam
em [`dados/usuarios.yml`](../../dados/usuarios.yml), e o `./scripts/subir.ps1` os envia
para a API ao final, pela [carga de dados](../../scripts/carga/carregar.py). Usam os
mesmos números de matrícula da situação acadêmica em `dados/academico.yml`, e o
usuário é o próprio número de matrícula:

| Usuário | Nome | No Serviço Acadêmico |
|---|---|---|
| `2021000123` | Ana Souza | Regular, já cursou `CCP0021` e `MAT0030` |
| `2021000999` | Bruno Lima | Pendência financeira: tudo é recusado |
| `2022000777` | Carla Dias | Calouro sem histórico |

Todos com a senha `matricula123` e o e-mail `aluno@example.com`. Mudou senha ou
e-mail no YAML? Rode a carga de novo (`docker compose --profile carga run --rm carga`):
o usuário é atualizado. Para receber o e-mail do resultado num endereço real, o
mais simples é se cadastrar pelo portal com ele.

## Persistência

SQLite em `/app/data/usuarios.db`, no volume `usuario_data`. O banco nasce com
`EnsureCreated`, sem migrations: mudou a entidade, recrie o volume.

## Configuração

| Variável | Padrão |
|---|---|
| `ConnectionStrings__Usuarios` | `Data Source=data/usuarios.db` (`/app/data/usuarios.db` no Compose) |
| `ADMIN_TOKEN` | vazio, o que desliga o `PUT` (no Compose, o `ADMIN_API_TOKEN` do `.env`) |

No Compose a API escuta na porta `8080` do container, publicada em
`127.0.0.1:5081`. Os outros serviços a acessam em `http://usuario-service:8080`.

## Estrutura

A API segue o padrão MVC do ASP.NET Core para Web APIs: os **controllers** recebem a
requisição e devolvem o HTTP, o **serviço** tem as regras e os **models** são os
contratos em JSON (numa API, a "view" é a própria resposta JSON).

| Caminho | Responsabilidade |
|---|---|
| `Program.cs` | Host web, injeção de dependência e `AddControllers` |
| `Controllers/` | `UsuariosController` (cadastro, consulta e carga), `AutenticacaoController` (login) e `HealthController` |
| `Models/` | Contratos da API: `CadastroRequest`, `UsuarioCargaRequest`, `AutenticacaoRequest`, `UsuarioResposta` e `Erro` |
| `Servicos/` | `UsuariosServico`: validação, hash da senha, geração da matrícula, carga e autenticação |
| `Configuracao/` | `TokenAdmin`, que protege o `PUT` |
| `Dados/` | `DbContext` do SQLite e `InicializadorBanco`, que cria o banco vazio |
| `Dominio/` | Entidade `Usuario` |

Respostas de erro sem mensagem própria (`401`, `404`) saem no formato padrão
`ProblemDetails` do ASP.NET Core; os clientes decidem pelo código HTTP.
