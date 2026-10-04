# Sistema de Matrícula Acadêmica com RabbitMQ

Portal PHP em Yii2 para o trabalho de Sistemas Distribuídos da FURB. O aluno monta
sua grade, recebe um protocolo e acompanha o resultado publicado pelo serviço
acadêmico. A comunicação entre serviços utiliza RabbitMQ.

## Documentação

- [Pré-requisitos e primeira execução](docs/pre-requisitos.md): Docker, `.env`, portas,
  inicialização, Windows/WSL e configuração do editor.
- [Testes e diagnóstico](docs/testes.md): verificações automáticas, portal, mensagens,
  simulador acadêmico e resultados esperados.
- [Integração RabbitMQ, C# e Java](docs/integracao-rabbitmq.md): usuários, permissões,
  filas, exchanges, contratos JSON, confirmações e retentativas.
- [Desenvolvimento e organização](docs/desenvolvimento.md): serviços, injeção de
  dependência, views, padrões de código e persistência.

## Executar

Configure o `.env` seguindo os [pré-requisitos](docs/pre-requisitos.md) antes de
iniciar. Execute na raiz, onde está `docker-compose.yml`:

```powershell
docker compose up -d --build
docker compose ps
```

O frontend instala as dependências pelo Composer dentro do Docker na primeira
inicialização. Aguarde `frontend` e `rabbitmq` ficarem saudáveis e `portal-results`
estar em execução.

- Portal: [localhost:8080](http://localhost:8080).
- Administração RabbitMQ: [localhost:15672](http://localhost:15672).
- Aluno de demonstração: `2021000123` / senha padrão `matricula123`.
- Administração do broker: usuário `admin`, senha `RABBITMQ_ADMIN_PASSWORD` do `.env`.

## Fluxo implementado

1. Login de demonstração, sessão e proteção CSRF.
2. Escolha de disciplinas, busca, filtros, resumo de créditos e validação no servidor.
3. Reserva persistente de protocolo e chave de idempotência em SQLite.
4. Publicação de JSON em `matricula.eventos`, com routing key `matricula.solicitada`,
   mensagem persistente, publisher confirm e verificação de retorno obrigatório.
5. Acompanhamento por protocolo. Em falhas de publicação, a mesma solicitação pode
   ser reenviada, preservando protocolo, conteúdo e timestamp.
6. O consumidor `portal-results` recebe os eventos acadêmicos e grava o resultado
   antes de confirmar a mensagem. A atualização é idempotente.

O Compose atual executa o portal, seu consumidor de resultados e o RabbitMQ.
Os serviços acadêmico C# e de notificação Java não estão implementados neste
repositório nem são iniciados por esse Compose. Sem o C# ou o simulador explícito
de testes, a solicitação permanece em processamento. Sem o Java, as notificações
ficam na fila, mas o portal pode apresentar o resultado normalmente.

Login, aluno, catálogo, horários e vagas são dados locais de demonstração. As vagas
são estimativas; o portal não aprova matrículas, aplica regras acadêmicas ou envia
e-mails. Essas responsabilidades pertencem aos serviços externos.

## Verificar e encerrar

```powershell
docker compose exec frontend composer cs
docker compose exec frontend composer test
docker compose exec frontend php tests/permissions.php
docker compose down
```

`down` preserva os volumes. `down -v` remove dependências, protocolos e mensagens
armazenados nos volumes deste projeto. Veja o [roteiro completo de testes](docs/testes.md)
para conferir o fluxo real de mensagens.
