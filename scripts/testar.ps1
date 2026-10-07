#Requires -Version 5.1
<#
.SYNOPSIS
    Verifica os três serviços e o fluxo de mensagens de ponta a ponta.

.DESCRIPTION
    Roda os testes do portal PHP, compila o serviço acadêmico (se o SDK .NET
    estiver instalado) e publica uma matrícula de verdade, conferindo se ela
    atravessa o broker, o C# e o Java até virar e-mail.

    O sistema precisa estar no ar: ./scripts/subir.ps1

.PARAMETER SomenteFluxo
    Pula os testes unitários e roda só a verificação de ponta a ponta.
#>
[CmdletBinding()]
param([switch]$SomenteFluxo)

$ErrorActionPreference = 'Continue'
$raiz = Split-Path -Parent $PSScriptRoot
Set-Location $raiz

$resultados = [ordered]@{}

function Etapa($texto) { Write-Host "`n==> $texto" -ForegroundColor Cyan }
function Ok($texto)    { Write-Host "    $texto" -ForegroundColor Green }
function Falha($texto) { Write-Host "    $texto" -ForegroundColor Red }
function Pulou($texto) { Write-Host "    $texto" -ForegroundColor Yellow }

function Registrar($nome, $estado) { $script:resultados[$nome] = $estado }

function Rodar($nome, [scriptblock]$comando) {
    & $comando

    if ($LASTEXITCODE -eq 0) {
        Ok "$nome OK"
        Registrar $nome 'OK'
    } else {
        Falha "$nome FALHOU"
        Registrar $nome 'FALHOU'
    }
}

# --- Serviços no ar ---------------------------------------------------------

Etapa 'Serviços no ar'

$esperados = @('rabbitmq', 'redis', 'frontend', 'portal-results', 'matricula-service', 'usuario-service', 'notificacao', 'mailpit')
$noAr = docker compose ps --services --filter status=running
$faltando = $esperados | Where-Object { $noAr -notcontains $_ }

if ($faltando) {
    Falha "Não estão rodando: $($faltando -join ', ')"
    Write-Host '    Suba o sistema antes: ./scripts/subir.ps1' -ForegroundColor Yellow
    exit 1
}

Ok "Os $($esperados.Count) serviços estão rodando"

# --- Testes por serviço -----------------------------------------------------

if (-not $SomenteFluxo) {
    Etapa 'Portal PHP: estilo, testes e permissões no broker'
    Rodar 'composer cs'         { docker compose exec -T frontend composer cs }
    Rodar 'composer test'       { docker compose exec -T frontend composer test }
    Rodar 'permissions.php'     { docker compose exec -T frontend php tests/permissions.php }

    Etapa 'Serviços C#: compilação'

    if (Get-Command dotnet -ErrorAction SilentlyContinue) {
        Rodar 'dotnet build'    { dotnet build backend/MatriculaService --nologo -v quiet }
        Rodar 'dotnet build usuarios' { dotnet build backend/UsuarioService --nologo -v quiet }
    } else {
        Pulou 'SDK .NET não instalado no host; as imagens Docker já compilaram os serviços'
        Registrar 'dotnet build' 'PULADO'
    }
}

# --- API do catálogo --------------------------------------------------------

Etapa 'API do catálogo (C#)'

try {
    $resposta = Invoke-WebRequest -UseBasicParsing -TimeoutSec 10 -Uri 'http://localhost:5080/api/turmas?semestre=2026/2'
    $turmas = [System.Text.Encoding]::UTF8.GetString($resposta.RawContentStream.ToArray()) | ConvertFrom-Json

    if (@($turmas).Count -gt 0) {
        Ok "GET /api/turmas devolveu $(@($turmas).Count) turmas"
        Registrar 'API do catálogo' 'OK'
    } else {
        Falha 'GET /api/turmas devolveu uma lista vazia'
        Registrar 'API do catálogo' 'FALHOU'
    }
} catch {
    Falha "GET /api/turmas falhou: $($_.Exception.Message)"
    Registrar 'API do catálogo' 'FALHOU'
}

# --- API de usuários --------------------------------------------------------

Etapa 'API de usuários (C#)'

# Um aluno novo a cada execução: o fluxo abaixo não depende do que já foi matriculado
$sufixo = -join ((48..57) + (97..122) | Get-Random -Count 8 | ForEach-Object { [char]$_ })
$novoUsuario = "teste-$sufixo"
$novaSenha = "senha-$sufixo"
$matriculaNova = $null

try {
    $corpo = @{ usuario = $novoUsuario; senha = $novaSenha; email = "$novoUsuario@example.com" } | ConvertTo-Json
    $cadastro = Invoke-RestMethod -Method Post -TimeoutSec 10 -Uri 'http://localhost:5081/api/usuarios' `
        -ContentType 'application/json' -Body $corpo
    $corpo = @{ usuario = $novoUsuario; senha = $novaSenha } | ConvertTo-Json
    $login = Invoke-RestMethod -Method Post -TimeoutSec 10 -Uri 'http://localhost:5081/api/autenticacao' `
        -ContentType 'application/json' -Body $corpo

    if ($cadastro.matricula -and $login.matricula -eq $cadastro.matricula) {
        $matriculaNova = $cadastro.matricula
        Ok "Usuário $novoUsuario cadastrado com a matrícula $matriculaNova e autenticado"
        Registrar 'API de usuários' 'OK'
    } else {
        Falha 'Cadastro ou login devolveram dados inesperados'
        Registrar 'API de usuários' 'FALHOU'
    }
} catch {
    Falha "Cadastro ou login falharam: $($_.Exception.Message)"
    Registrar 'API de usuários' 'FALHOU'
}

# Pergunta ao Redis do portal (banco 1) em que situação o protocolo ficou.
function Consultar($protocolo) {
    $comando = "REDISCLI_AUTH=`$REDIS_PASSWORD redis-cli -n 1 HGET portal:solicitacao:$protocolo status"

    return (docker compose exec -T redis sh -c $comando 2>$null | Out-String).Trim()
}

# --- Fluxo de ponta a ponta -------------------------------------------------

Etapa 'Fluxo de ponta a ponta'

if ($matriculaNova) {
    Write-Host "    Publicando uma solicitação do aluno novo $matriculaNova pelo portal..."
    $saida = docker compose exec -T frontend php tests/broker.php --demo-request $matriculaNova 2>&1
} else {
    Write-Host '    Publicando uma solicitação do aluno de demonstração pelo portal...'
    $saida = docker compose exec -T frontend php tests/broker.php --demo-request 2>&1
}
$protocolo = ($saida | Select-String -Pattern 'MAT-\d{4}-\d-\d+').Matches.Value | Select-Object -First 1

if (-not $protocolo) {
    Falha 'Não foi possível criar a solicitação:'
    $saida | ForEach-Object { Write-Host "      $_" }
    Registrar 'fluxo ponta a ponta' 'FALHOU'
} else {
    Ok "Protocolo $protocolo publicado em matricula.solicitada"

    $limite = (Get-Date).AddSeconds(45)
    $temEmail = $false
    $temProjecao = $false

    while ((Get-Date) -lt $limite -and -not ($temEmail -and $temProjecao)) {
        Start-Sleep -Seconds 2

        if (-not $temEmail) {
            try {
                # O Windows PowerShell decodifica JSON sem charset como ISO-8859-1
                # e os acentos do assunto saem errados; por isso lemos os bytes.
                $resposta = Invoke-WebRequest -UseBasicParsing -TimeoutSec 5 `
                    -Uri 'http://localhost:8025/api/v1/messages?limit=50'
                $caixa = [System.Text.Encoding]::UTF8.GetString($resposta.RawContentStream.ToArray()) |
                    ConvertFrom-Json
                $temEmail = [bool]($caixa.messages | Where-Object { $_.Subject -like "*$protocolo*" })
            } catch { }
        }

        if (-not $temProjecao) {
            $situacao = (Consultar $protocolo)
            $temProjecao = $situacao -and $situacao -ne 'AGUARDANDO'
        }
    }

    if ($temProjecao) {
        Ok "Portal projetou o resultado: $situacao"
    } else {
        Falha 'O portal não projetou o resultado (veja: docker compose logs portal-results)'
    }

    if ($temEmail) {
        $msg = $caixa.messages | Where-Object { $_.Subject -like "*$protocolo*" } | Select-Object -First 1
        $para = ($msg.To | ForEach-Object { $_.Address }) -join ', '
        Ok "E-mail entregue para $para"
        Write-Host "      $($msg.Subject)"
    } else {
        Falha 'Nenhum e-mail chegou no Mailpit (veja: docker compose logs notificacao)'
    }

    Registrar 'fluxo ponta a ponta' $(if ($temEmail -and $temProjecao) { 'OK' } else { 'FALHOU' })
}

# --- DLQ --------------------------------------------------------------------

Etapa 'Fila de mensagens mortas'

$dlq = docker compose exec -T rabbitmq rabbitmqctl list_queues -p matricula --quiet name messages 2>$null |
    Select-String -Pattern '^matricula\.dlq\s+(\d+)'

if ($dlq) {
    $quantas = [int]$dlq.Matches.Groups[1].Value

    if ($quantas -eq 0) {
        Ok 'matricula.dlq vazia'
        Registrar 'DLQ vazia' 'OK'
    } else {
        Pulou "matricula.dlq tem $quantas mensagem(ns) — esperado se você testou falhas"
        Registrar 'DLQ vazia' "$quantas mensagens"
    }
} else {
    Pulou 'Não foi possível ler a DLQ'
    Registrar 'DLQ vazia' 'PULADO'
}

# --- Resumo -----------------------------------------------------------------

Write-Host "`n==> Resumo" -ForegroundColor Cyan

foreach ($item in $resultados.GetEnumerator()) {
    $cor = switch ($item.Value) { 'OK' { 'Green' } 'FALHOU' { 'Red' } default { 'Yellow' } }
    Write-Host ('    {0,-24} {1}' -f $item.Key, $item.Value) -ForegroundColor $cor
}

Write-Host ''

if ($resultados.Values -contains 'FALHOU') { exit 1 }

exit 0