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

for servico in rabbitmq redis frontend portal-results matricula-service usuario-service notificacao mailpit; do
    grep -qx "$servico" <<<"$NO_AR" || FALTANDO="$FALTANDO $servico"
done

if [ -n "$FALTANDO" ]; then
    falha "Nao estao rodando:$FALTANDO"
    pulou 'Suba o sistema antes: ./scripts/subir.sh'
    exit 1
fi

ok 'Os 8 servicos estao rodando'

# --- Testes por servico -----------------------------------------------------

if [ "$SOMENTE_FLUXO" -eq 0 ]; then
    etapa 'Portal PHP: estilo, testes e permissoes no broker'
    rodar 'composer cs'     docker compose exec -T frontend composer cs
    rodar 'composer test'   docker compose exec -T frontend composer test
    rodar 'permissions.php' docker compose exec -T frontend php tests/permissions.php

    etapa 'Servicos C#: compilacao'

    if command -v dotnet >/dev/null 2>&1; then
        rodar 'dotnet build' dotnet build backend/MatriculaService --nologo -v quiet
        rodar 'dotnet build usuarios' dotnet build backend/UsuarioService --nologo -v quiet
    else
        pulou 'SDK .NET nao instalado no host; as imagens Docker ja compilaram os servicos'
        registrar 'dotnet build' 'PULADO'
    fi
fi

# --- API do catalogo --------------------------------------------------------

etapa 'API do catalogo (C#)'

TURMAS="$(curl -fsS 'http://localhost:5080/api/turmas?semestre=2026/2' 2>/dev/null | grep -o '"chave"' | wc -l | tr -d '[:space:]')"

if [ "${TURMAS:-0}" -gt 0 ]; then
    ok "GET /api/turmas devolveu $TURMAS turmas"
    registrar 'API do catalogo' 'OK'
else
    falha 'GET /api/turmas falhou ou devolveu uma lista vazia'
    registrar 'API do catalogo' 'FALHOU'
fi

# --- API de usuarios --------------------------------------------------------

etapa 'API de usuarios (C#)'

# Um aluno novo a cada execucao: o fluxo abaixo nao depende do que ja foi matriculado
SUFIXO="$(LC_ALL=C tr -dc 'a-z0-9' </dev/urandom | head -c 8)"
NOVO_USUARIO="teste-$SUFIXO"
NOVA_SENHA="senha-$SUFIXO"
CADASTRO="$(curl -fsS -X POST -H 'Content-Type: application/json' \
    -d "{\"usuario\":\"$NOVO_USUARIO\",\"senha\":\"$NOVA_SENHA\",\"email\":\"$NOVO_USUARIO@example.com\"}" \
    http://localhost:5081/api/usuarios 2>/dev/null)"
MATRICULA_NOVA="$(grep -oE '"matricula":"[0-9]+"' <<<"$CADASTRO" | grep -oE '[0-9]+')"
LOGIN="$(curl -fsS -X POST -H 'Content-Type: application/json' \
    -d "{\"usuario\":\"$NOVO_USUARIO\",\"senha\":\"$NOVA_SENHA\"}" \
    http://localhost:5081/api/autenticacao 2>/dev/null)"

if [ -n "$MATRICULA_NOVA" ] && grep -q "\"matricula\":\"$MATRICULA_NOVA\"" <<<"$LOGIN"; then
    ok "Usuario $NOVO_USUARIO cadastrado com a matricula $MATRICULA_NOVA e autenticado"
    registrar 'API de usuarios' 'OK'
else
    falha 'Cadastro ou login falharam'
    registrar 'API de usuarios' 'FALHOU'
    MATRICULA_NOVA=''
fi

# Pergunta ao Redis do portal (banco 1) em que situacao o protocolo ficou.
consultar() {
    docker compose exec -T redis sh -c \
        "REDISCLI_AUTH=\$REDIS_PASSWORD redis-cli -n 1 HGET portal:solicitacao:$1 status" \
        2>/dev/null | tr -d '[:space:]\r'
}

# --- Fluxo de ponta a ponta -------------------------------------------------

etapa 'Fluxo de ponta a ponta'

if [ -n "$MATRICULA_NOVA" ]; then
    echo "    Publicando uma solicitacao do aluno novo $MATRICULA_NOVA pelo portal..."
    SAIDA="$(docker compose exec -T frontend php tests/broker.php --demo-request "$MATRICULA_NOVA" 2>&1)"
else
    echo '    Publicando uma solicitacao do aluno de demonstracao pelo portal...'
    SAIDA="$(docker compose exec -T frontend php tests/broker.php --demo-request 2>&1)"
fi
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