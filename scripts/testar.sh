#!/usr/bin/env bash
# Verifica os tres servicos e o fluxo de mensagens de ponta a ponta.
# O sistema precisa estar no ar: ./scripts/subir.sh
#
#   ./scripts/testar.sh                 tudo
#   ./scripts/testar.sh --somente-fluxo pula os testes unitarios
set -uo pipefail

cd "$(dirname "$0")/.."

SOMENTE_FLUXO=0

for arg in "$@"; do
    case "$arg" in
        --somente-fluxo) SOMENTE_FLUXO=1 ;;
        -h|--help)       sed -n '2,6p' "$0"; exit 0 ;;
        *)               echo "Opcao desconhecida: $arg" >&2; exit 1 ;;
    esac
done

etapa() { printf '\n\033[36m==> %s\033[0m\n' "$1"; }
ok()    { printf '    \033[32m%s\033[0m\n' "$1"; }
falha() { printf '    \033[31m%s\033[0m\n' "$1"; }
pulou() { printf '    \033[33m%s\033[0m\n' "$1"; }

RESUMO=()
HOUVE_FALHA=0

registrar() {
    RESUMO+=("$1|$2")
    [ "$2" = 'FALHOU' ] && HOUVE_FALHA=1
    return 0
}

rodar() {
    local nome="$1"; shift

    if "$@"; then
        ok "$nome OK"
        registrar "$nome" 'OK'
    else
        falha "$nome FALHOU"
        registrar "$nome" 'FALHOU'
    fi
}

# --- Servicos no ar ---------------------------------------------------------

etapa 'Servicos no ar'

NO_AR="$(docker compose ps --services --filter status=running | tr -d '\r')"
FALTANDO=''

for servico in rabbitmq frontend portal-results matricula-service notificacao mailpit; do
    grep -qx "$servico" <<<"$NO_AR" || FALTANDO="$FALTANDO $servico"
done

if [ -n "$FALTANDO" ]; then
    falha "Nao estao rodando:$FALTANDO"
    pulou 'Suba o sistema antes: ./scripts/subir.sh'
    exit 1
fi

ok 'Os 6 servicos estao rodando'

# --- Testes por servico -----------------------------------------------------

if [ "$SOMENTE_FLUXO" -eq 0 ]; then
    etapa 'Portal PHP: estilo, testes e permissoes no broker'
    rodar 'composer cs'     docker compose exec -T frontend composer cs
    rodar 'composer test'   docker compose exec -T frontend composer test
    rodar 'permissions.php' docker compose exec -T frontend php tests/permissions.php

    etapa 'Servico Academico C#: compilacao'

    if command -v dotnet >/dev/null 2>&1; then
        rodar 'dotnet build' dotnet build backend/MatriculaService --nologo -v quiet
    else
        pulou 'SDK .NET nao instalado no host; a imagem Docker ja compilou o servico'
        registrar 'dotnet build' 'PULADO'
    fi
fi

# Pergunta ao banco do portal em que situacao o protocolo ficou.
consultar() {
    docker compose exec -T frontend php -r "
        \$d = new PDO('sqlite:/var/www/html/runtime/portal.sqlite');
        \$q = \$d->prepare('SELECT status FROM requests WHERE protocolo = ?');
        \$q->execute(['$1']); echo (\$q->fetchColumn() ?: '');
    " 2>/dev/null | tr -d '[:space:]\r'
}

# --- Fluxo de ponta a ponta -------------------------------------------------

etapa 'Fluxo de ponta a ponta'

echo '    Publicando uma solicitacao de matricula pelo portal...'
SAIDA="$(docker compose exec -T frontend php tests/broker.php --demo-request 2>&1)"
PROTOCOLO="$(grep -oE 'MAT-[0-9]{4}-[0-9]-[0-9]+' <<<"$SAIDA" | head -n1 | tr -d '\r')"

if [ -z "$PROTOCOLO" ]; then
    falha 'Nao foi possivel criar a solicitacao:'
    sed 's/^/      /' <<<"$SAIDA"
    registrar 'fluxo ponta a ponta' 'FALHOU'
else
    ok "Protocolo $PROTOCOLO publicado em matricula.solicitada"

    LIMITE=$(( $(date +%s) + 45 ))
    TEM_EMAIL=0
    TEM_PROJECAO=0
    SITUACAO=''

    while [ "$(date +%s)" -lt "$LIMITE" ]; do
        [ "$TEM_EMAIL" -eq 1 ] && [ "$TEM_PROJECAO" -eq 1 ] && break
        sleep 2

        if [ "$TEM_EMAIL" -eq 0 ] \
            && curl -fsS "http://localhost:8025/api/v1/messages?limit=50" 2>/dev/null \
            | grep -q "$PROTOCOLO"; then
            TEM_EMAIL=1
        fi

        if [ "$TEM_PROJECAO" -eq 0 ]; then
            SITUACAO="$(consultar "$PROTOCOLO")"
            [ -n "$SITUACAO" ] && [ "$SITUACAO" != 'AGUARDANDO' ] && TEM_PROJECAO=1
        fi
    done

    if [ "$TEM_PROJECAO" -eq 1 ]; then
        ok "Portal projetou o resultado: $SITUACAO"
    else
        falha 'O portal nao projetou o resultado (veja: docker compose logs portal-results)'
    fi

    if [ "$TEM_EMAIL" -eq 1 ]; then
        ok 'E-mail entregue (veja em http://localhost:8025)'
    else
        falha 'Nenhum e-mail chegou no Mailpit (veja: docker compose logs notificacao)'
    fi

    if [ "$TEM_EMAIL" -eq 1 ] && [ "$TEM_PROJECAO" -eq 1 ]; then
        registrar 'fluxo ponta a ponta' 'OK'
    else
        registrar 'fluxo ponta a ponta' 'FALHOU'
    fi
fi

# --- DLQ --------------------------------------------------------------------

etapa 'Fila de mensagens mortas'

QUANTAS="$(docker compose exec -T rabbitmq rabbitmqctl list_queues -p matricula --quiet name messages 2>/dev/null \
    | tr -d '\r' | awk '$1 == "matricula.dlq" { print $2 }')"

if [ -z "$QUANTAS" ]; then
    pulou 'Nao foi possivel ler a DLQ'
    registrar 'DLQ vazia' 'PULADO'
elif [ "$QUANTAS" -eq 0 ]; then
    ok 'matricula.dlq vazia'
    registrar 'DLQ vazia' 'OK'
else
    pulou "matricula.dlq tem $QUANTAS mensagem(ns) - esperado se voce testou falhas"
    registrar 'DLQ vazia' "$QUANTAS mensagens"
fi

# --- Resumo -----------------------------------------------------------------

etapa 'Resumo'

for item in "${RESUMO[@]}"; do
    printf '    %-24s %s\n' "${item%%|*}" "${item##*|}"
done

printf '\n'
exit "$HOUVE_FALHA"