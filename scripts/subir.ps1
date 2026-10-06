#Requires -Version 5.1
<#
.SYNOPSIS
    Sobe o sistema de matrícula inteiro: broker, portal, serviço acadêmico e notificação.

.DESCRIPTION
    Na primeira execução cria o .env com senhas aleatórias para o RabbitMQ.
    Depois constrói as imagens, sobe os containers e espera ficarem prontos.

.PARAMETER Recriar
    Apaga volumes e dados antes de subir. Use depois de mexer no definitions.json.

.PARAMETER SemBuild
    Pula a construção das imagens. Mais rápido quando nada de código mudou.

.PARAMETER SemCarga
    Não roda a carga de dados/usuarios.yml e dados/academico.yml no final.

.EXAMPLE
    ./scripts/subir.ps1
.EXAMPLE
    ./scripts/subir.ps1 -Recriar
#>
[CmdletBinding()]
param(
    [switch]$Recriar,
    [switch]$SemBuild,
    [switch]$SemCarga
)

$ErrorActionPreference = 'Stop'
$raiz = Split-Path -Parent $PSScriptRoot
Set-Location $raiz

function Etapa($texto) { Write-Host "`n==> $texto" -ForegroundColor Cyan }
function Ok($texto)    { Write-Host "    $texto" -ForegroundColor Green }
function Aviso($texto) { Write-Host "    $texto" -ForegroundColor Yellow }

function Parar($texto) {
    Write-Host "`nERRO: $texto" -ForegroundColor Red
    exit 1
}

# --- Docker -----------------------------------------------------------------

Etapa 'Verificando o Docker'

if (-not (Get-Command docker -ErrorAction SilentlyContinue)) {
    Parar 'Docker não encontrado. Instale o Docker Desktop: https://docs.docker.com/desktop/'
}

docker info 2>&1 | Out-Null

if ($LASTEXITCODE -ne 0) {
    Parar 'O Docker não está respondendo. Abra o Docker Desktop e espere ele iniciar.'
}

docker compose version 2>&1 | Out-Null

if ($LASTEXITCODE -ne 0) {
    Parar 'Docker Compose v2 não disponível. Atualize o Docker Desktop.'
}

Ok 'Docker respondendo'

# --- .env -------------------------------------------------------------------

Etapa 'Conferindo o .env'

function NovaSenha {
    $bytes = New-Object byte[] 18
    [System.Security.Cryptography.RandomNumberGenerator]::Create().GetBytes($bytes)

    return ([System.BitConverter]::ToString($bytes) -replace '-').ToLower()
}

$senhas = @(
    'RABBITMQ_ADMIN_PASSWORD',
    'RABBITMQ_PORTAL_PASSWORD',
    'RABBITMQ_ACADEMICO_PASSWORD',
    'RABBITMQ_NOTIFICACAO_PASSWORD',
    'RABBITMQ_RESULTADOS_PASSWORD',
    'REDIS_PASSWORD',
    'ADMIN_API_TOKEN'
)

if (-not (Test-Path '.env')) {
    Copy-Item '.env.example' '.env'
    Ok '.env criado a partir do .env.example'
}

$env_texto = [System.IO.File]::ReadAllText((Resolve-Path '.env'))
$geradas = @()

foreach ($chave in $senhas) {
    if ($env_texto -match "(?m)^$chave=\s*$") {
        $env_texto = $env_texto -replace "(?m)^$chave=\s*$", "$chave=$(NovaSenha)"
        $geradas += $chave
    } elseif ($env_texto -notmatch "(?m)^$chave=") {
        # .env criado antes desta chave existir no .env.example
        if ($env_texto -and -not $env_texto.EndsWith("`n")) { $env_texto += "`n" }
        $env_texto += "$chave=$(NovaSenha)`n"
        $geradas += $chave
    }
}

if ($geradas.Count -gt 0) {
    [System.IO.File]::WriteAllText(
        (Resolve-Path '.env'), $env_texto, (New-Object System.Text.UTF8Encoding $false))
    Ok "Senha gerada para: $($geradas -join ', ')"
} else {
    Ok 'Senhas já definidas'
}

docker compose config --quiet

if ($LASTEXITCODE -ne 0) { Parar 'docker-compose.yml ou .env inválidos.' }

# --- Subir ------------------------------------------------------------------

if ($Recriar) {
    Etapa 'Apagando containers e volumes'
    docker compose down -v --remove-orphans
}

Etapa 'Construindo e subindo os serviços'

if ($SemBuild) {
    Aviso 'Pulando a construção (-SemBuild)'
    docker compose up -d --remove-orphans
} else {
    Aviso 'A primeira execução compila C#, Java e PHP. Pode levar alguns minutos.'
    docker compose up -d --build --remove-orphans
}

if ($LASTEXITCODE -ne 0) { Parar 'Falha ao subir os serviços. Veja a saída acima.' }

# --- Esperar ----------------------------------------------------------------

Etapa 'Esperando os serviços ficarem prontos'

$saudaveis = @('rabbitmq', 'redis', 'frontend', 'mailpit')
$ativos = @('matricula-service', 'usuario-service', 'notificacao', 'portal-results')
$limite = (Get-Date).AddMinutes(3)

while ($true) {
    $pendentes = @()

    foreach ($servico in $saudaveis) {
        $id = (docker compose ps -q $servico) | Select-Object -First 1

        if (-not $id) { $pendentes += $servico; continue }

        $estado = docker inspect -f '{{if .State.Health}}{{.State.Health.Status}}{{else}}{{.State.Status}}{{end}}' $id

        if ($estado -ne 'healthy' -and $estado -ne 'running') { $pendentes += "$servico ($estado)" }
    }

    foreach ($servico in $ativos) {
        $id = (docker compose ps -q $servico) | Select-Object -First 1

        if (-not $id) { $pendentes += $servico; continue }

        $estado = docker inspect -f '{{.State.Status}}' $id

        if ($estado -ne 'running') { $pendentes += "$servico ($estado)" }
    }

    if ($pendentes.Count -eq 0) { break }

    if ((Get-Date) -gt $limite) {
        Write-Host ''
        Aviso "Ainda não ficaram prontos: $($pendentes -join ', ')"
        Aviso 'Veja o que houve com: docker compose logs --tail 50'
        break
    }

    Write-Host '.' -NoNewline
    Start-Sleep -Seconds 3
}

Write-Host ''
docker compose ps --format 'table {{.Service}}\t{{.Status}}'

# --- Carga de dados ---------------------------------------------------------

$cargaFalhou = $false

if ($SemCarga) {
    Etapa 'Carga de dados'
    Aviso 'Pulando a carga (-SemCarga)'
} else {
    Etapa 'Carregando dados/usuarios.yml e dados/academico.yml'

    if (-not $SemBuild) {
        docker compose --profile carga build carga
    }

    docker compose --profile carga run --rm carga

    if ($LASTEXITCODE -ne 0) {
        $cargaFalhou = $true
        Aviso 'A carga falhou (veja acima). Os serviços estão no ar; corrija o YAML e rode de novo:'
        Aviso '  docker compose --profile carga run --rm carga'
    }
}

# --- Pronto -----------------------------------------------------------------

Write-Host ''

if ($cargaFalhou) {
    Write-Host 'No ar, mas sem todos os dados de demonstração.' -ForegroundColor Yellow
} else {
    Write-Host 'Pronto.' -ForegroundColor Green
}

Write-Host ''
Write-Host '  Portal de Matricula   http://localhost:8080' -ForegroundColor White
Write-Host '    usuario 2021000123 / senha matricula123 (dados/usuarios.yml), ou crie uma conta em /cadastro'
Write-Host '  API do catalogo (C#)  http://localhost:5080/api/turmas' -ForegroundColor White
Write-Host '    especificacao OpenAPI em http://localhost:5080/openapi/v1.json'
Write-Host '  API de usuarios (C#)  http://localhost:5081/openapi/v1.json' -ForegroundColor White
Write-Host '  Painel RabbitMQ       http://localhost:15672' -ForegroundColor White
Write-Host '    usuario admin / senha RABBITMQ_ADMIN_PASSWORD do .env'
Write-Host '  Caixa de e-mail       http://localhost:8025' -ForegroundColor White
Write-Host ''
Write-Host '  Acompanhar o fluxo    docker compose logs -f matricula-service notificacao portal-results'
Write-Host '  Verificar tudo        ./scripts/testar.ps1'
Write-Host ''