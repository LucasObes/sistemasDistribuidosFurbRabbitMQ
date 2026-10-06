#!/usr/bin/env bash
# Sobe o sistema de matricula inteiro: broker, portal, servico academico e notificacao.
#
#   ./scripts/subir.sh              sobe tudo
#   ./scripts/subir.sh --recriar    apaga volumes e dados antes de subir
#   ./scripts/subir.sh --sem-build  pula a construcao das imagens
#   ./scripts/subir.sh --sem-carga  nao carrega dados/usuarios.yml e dados/academico.yml
set -euo pipefail

cd "$(dirname "$0")/.."

RECRIAR=0
SEM_BUILD=0
SEM_CARGA=0

for arg in "$@"; do
    case "$arg" in
        --recriar)   RECRIAR=1 ;;
        --sem-build) SEM_BUILD=1 ;;
        --sem-carga) SEM_CARGA=1 ;;
        -h|--help)   sed -n '2,7p' "$0"; exit 0 ;;
        *)           echo "Opcao desconhecida: $arg" >&2; exit 1 ;;
    esac
done

etapa() { printf '\n\033[36m==> %s\033[0m\n' "$1"; }
ok()    { printf '    \033[32m%s\033[0m\n' "$1"; }
aviso() { printf '    \033[33m%s\033[0m\n' "$1"; }
parar() { printf '\n\033[31mERRO: %s\033[0m\n' "$1" >&2; exit 1; }

# --- Docker -----------------------------------------------------------------

etapa 'Verificando o Docker'

command -v docker >/dev/null 2>&1 \
    || parar 'Docker nao encontrado. Instale: https://docs.docker.com/engine/install/'

docker info >/dev/null 2>&1 \
    || parar 'O Docker nao esta respondendo. Inicie o daemon e tente de novo.'

docker compose version >/dev/null 2>&1 \
    || parar 'Docker Compose v2 nao disponivel. Atualize o Docker.'

ok 'Docker respondendo'

# --- .env -------------------------------------------------------------------

etapa 'Conferindo o .env'

nova_senha() {
    if command -v openssl >/dev/null 2>&1; then
        openssl rand -hex 18
    else
        head -c 18 /dev/urandom | od -An -tx1 | tr -d ' \n'
    fi
}

if [ ! -f .env ]; then
    cp .env.example .env
    ok '.env criado a partir do .env.example'
fi

GERADAS=()

for chave in RABBITMQ_ADMIN_PASSWORD RABBITMQ_PORTAL_PASSWORD \
             RABBITMQ_ACADEMICO_PASSWORD RABBITMQ_NOTIFICACAO_PASSWORD \
             RABBITMQ_RESULTADOS_PASSWORD REDIS_PASSWORD ADMIN_API_TOKEN; do
    if grep -qE "^${chave}=[[:space:]]*$" .env; then
        senha="$(nova_senha)"
        sed -i.bak -E "s|^${chave}=[[:space:]]*$|${chave}=${senha}|" .env
        rm -f .env.bak
        GERADAS+=("$chave")
    elif ! grep -qE "^${chave}=" .env; then
        # .env criado antes desta chave existir no .env.example
        [ -n "$(tail -c1 .env)" ] && printf '\n' >> .env
        printf '%s=%s\n' "$chave" "$(nova_senha)" >> .env
        GERADAS+=("$chave")
    fi
done

if [ ${#GERADAS[@]} -gt 0 ]; then
    ok "Senha gerada para: ${GERADAS[*]}"
else
    ok 'Senhas ja definidas'
fi

docker compose config --quiet || parar 'docker-compose.yml ou .env invalidos.'

# --- Subir ------------------------------------------------------------------

if [ "$RECRIAR" -eq 1 ]; then
    etapa 'Apagando containers e volumes'
    docker compose down -v --remove-orphans
fi

etapa 'Construindo e subindo os servicos'

if [ "$SEM_BUILD" -eq 1 ]; then
    aviso 'Pulando a construcao (--sem-build)'
    docker compose up -d --remove-orphans
else
    aviso 'A primeira execucao compila C#, Java e PHP. Pode levar alguns minutos.'
    docker compose up -d --build --remove-orphans
fi

# --- Esperar ----------------------------------------------------------------

etapa 'Esperando os servicos ficarem prontos'

estado_de() {
    local id
    id="$(docker compose ps -q "$1" | head -n1 | tr -d '\r')"

    if [ -z "$id" ]; then
        echo 'ausente'
        return
    fi

    docker inspect -f '{{if .State.Health}}{{.State.Health.Status}}{{else}}{{.State.Status}}{{end}}' "$id" | tr -d '\r'
}

LIMITE=$(( $(date +%s) + 180 ))

while :; do
    PENDENTES=()

    for servico in rabbitmq redis frontend mailpit matricula-service usuario-service notificacao portal-results; do
        estado="$(estado_de "$servico")"

        case "$estado" in
            healthy|running) ;;
            *) PENDENTES+=("$servico ($estado)") ;;
        esac
    done

    [ ${#PENDENTES[@]} -eq 0 ] && break

    if [ "$(date +%s)" -gt "$LIMITE" ]; then
        printf '\n'
        aviso "Ainda nao ficaram prontos: ${PENDENTES[*]}"
        aviso 'Veja o que houve com: docker compose logs --tail 50'
        break
    fi

    printf '.'
    sleep 3
done

printf '\n'
docker compose ps --format 'table {{.Service}}\t{{.Status}}'

# --- Carga de dados ---------------------------------------------------------

CARGA_FALHOU=0

if [ "$SEM_CARGA" -eq 1 ]; then
    etapa 'Carga de dados'
    aviso 'Pulando a carga (--sem-carga)'
else
    etapa 'Carregando dados/usuarios.yml e dados/academico.yml'

    [ "$SEM_BUILD" -eq 1 ] || docker compose --profile carga build carga

    if ! docker compose --profile carga run --rm carga; then
        CARGA_FALHOU=1
        aviso 'A carga falhou (veja acima). Os servicos estao no ar; corrija o YAML e rode de novo:'
        aviso '  docker compose --profile carga run --rm carga'
    fi
fi

# --- Pronto -----------------------------------------------------------------

if [ "$CARGA_FALHOU" -eq 1 ]; then
    TITULO='No ar, mas sem todos os dados de demonstracao.'
else
    TITULO='Pronto.'
fi

cat <<FIM

${TITULO}

  Portal de Matricula   http://localhost:8080
    usuario 2021000123 / senha matricula123 (dados/usuarios.yml), ou crie uma conta em /cadastro
  API do catalogo (C#)  http://localhost:5080/api/turmas
    especificacao OpenAPI em http://localhost:5080/openapi/v1.json
  API de usuarios (C#)  http://localhost:5081/openapi/v1.json
  Painel RabbitMQ       http://localhost:15672
    usuario admin / senha RABBITMQ_ADMIN_PASSWORD do .env
  Caixa de e-mail       http://localhost:8025

  Acompanhar o fluxo    docker compose logs -f matricula-service notificacao portal-results
  Verificar tudo        ./scripts/testar.sh

FIM