# Desenvolvimento e organização

Este documento trata do **Portal PHP**. Os outros serviços têm documentação
própria: [Serviço Acadêmico C#](../backend/MatriculaService/README.md) e
[Serviço de Notificação Java](../notificacao/README.md).

## Estrutura do repositório

| Caminho | Serviço |
|---|---|
| `frontend/` | Portal de Matrícula e consumidor de resultados (PHP/Yii2) |
| `backend/MatriculaService/` | Serviço Acadêmico (C#/.NET) |
| `notificacao/` | Serviço de Notificação (Java) |
| `rabbitmq/` | Topologia, políticas e inicialização do broker |
| `scripts/` | `subir` e `testar`, nas versões PowerShell e shell |
| `docs/` | Esta documentação |

## Estrutura do portal

| Caminho | Responsabilidade |
|---|---|
| `frontend/controllers/` | Ações HTTP, acesso, formulários e renderização |
| `frontend/commands/` | Consumidor de resultados via console Yii |
| `frontend/services/` | Catálogo, publicação, matrícula e persistência |
| `frontend/bootstrap/` | Registro das dependências web e console |
| `frontend/views/` | Templates PHP/HTML com parâmetros documentados |
| `frontend/config/` | Configurações de aplicação e parâmetros |
| `frontend/tests/` | Testes em memória e verificações do broker |
| `frontend/web/` | Raiz pública, CSS e JavaScript |

Arquivos e classes em `services/` usam o sufixo `Service`:

| Serviço | Responsabilidade |
|---|---|
| `CatalogService` | Catálogo de demonstração e validação da seleção |
| `BrokerService` | Construção da conexão AMQP a partir do ambiente |
| `PublisherService` | Interface do publicador de solicitações |
| `RabbitPublisherService` | Publicação com confirmação e verificação de retorno |
| `RequestStoreService` | Protocolos e projeção de resultados em SQLite |
| `EnrollmentService` | Reserva, publicação e reenvio idempotente |

Os nomes de arquivo correspondem aos nomes de classe/interface, conforme o
autoload PSR-4 `app\` do Composer. PHP e Composer executam dentro do Docker.

## Injeção de dependência

`bootstrap/InjecaoDependenciaBootstrap.php` implementa `BootstrapInterface` e é
carregado por `config/web.php` e `config/console.php`. Registra `RequestStoreService`,
`EnrollmentService` e o vínculo `PublisherService` → `RabbitPublisherService` com
`Yii::$container->set()`.

Os controllers recebem serviços pelo construtor. `EnrollmentService` recebe o
repositório e a interface do publicador; os testes podem substituir os registros
por objetos em memória. O registro não abre uma conexão AMQP antecipadamente.
Veja a [documentação do container Yii](https://www.yiiframework.com/doc/guide/2.0/en/concept-di-container).

## Views e padrões

As seis views documentam com `@var` os parâmetros recebidos e o objeto `View`.
O HTML usa quatro espaços de indentação e atributos longos em linhas separadas.
A interface utiliza CSS e JavaScript próprios, sem o framework visual Bootstrap.
O bootstrap de inicialização do Yii registra serviços e tem outra finalidade.

```powershell
docker compose exec frontend composer cs
docker compose exec frontend composer cs:fix
docker compose exec frontend composer test
```

`phpcs.xml` verifica [PSR-12](https://www.php-fig.org/psr/psr-12/) em classes,
configurações, bootstrap, testes, código público e views. Dependências e arquivos
gerados ficam fora da análise. `cs:fix` aplica correções automáticas.

Além do PSR-12, o projeto exige linhas em branco antes de estruturas de controle
e chamadas globais isoladas, após blocos concluídos e antes de retornos precedidos
por outras instruções. Cláusulas encadeadas e fechamentos consecutivos permanecem
juntos. A primeira instrução de um bloco fica junto da abertura. Essas regras
adicionais são verificadas pelo sniff em `coding-standard/Portal/` fora das views.
Nas views, revise também a hierarquia do HTML.

Classes utilizadas no código devem ser importadas com `use`. Preserve a indentação
de continuação das expressões e evite separar chamadas dos seus argumentos.
A `.editorconfig` e a `.gitattributes` mantêm indentação, UTF-8 e LF nos arquivos PHP.

## Arquivos e persistência

`frontend/` é montado em `/var/www/html`. Alterações de código aparecem no frontend
sem reconstruir a imagem. O Apache serve apenas `frontend/web/`. Mudanças do
Dockerfile exigem reconstrução; mudanças do `.env` exigem recriação dos containers.

O consumidor é um processo contínuo: após editar classes utilizadas por ele,
reinicie-o para carregar o código atualizado:

```powershell
docker compose restart portal-results
```

Dependências, runtime/SQLite e dados RabbitMQ usam volumes persistentes. SQLite
armazena apenas solicitações, protocolos e resultados do portal; o banco e as regras
acadêmicas são responsabilidade do C#. O ACK de resultados ocorre após a gravação.

As páginas de contato/sobre, CAPTCHA, Gii, Debug, Faker e demais exemplos do template
Yii foram removidos. A estrutura do framework, o bootstrap de console e a licença
foram preservados. Para configuração do editor, veja [os pré-requisitos](pre-requisitos.md).
