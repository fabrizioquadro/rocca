# Gera o PDF da proposta a partir do HTML usando o Chrome em modo headless.
# Uso: pwsh -File docs\gerar-pdf.ps1

$ErrorActionPreference = 'Stop'

$docs = Split-Path -Parent $MyInvocation.MyCommand.Path
$html = Join-Path $docs 'proposta-sistema.html'
$pdf  = Join-Path $docs 'Proposta-Sistema-Gestao-Clinica.pdf'

$chromes = @(
    'C:\Program Files\Google\Chrome\Application\chrome.exe',
    'C:\Program Files (x86)\Google\Chrome\Application\chrome.exe',
    'C:\Program Files (x86)\Microsoft\Edge\Application\msedge.exe',
    'C:\Program Files\Microsoft\Edge\Application\msedge.exe'
)

$browser = $chromes | Where-Object { Test-Path $_ } | Select-Object -First 1

if (-not $browser) {
    throw 'Chrome ou Edge não encontrado. Instale um deles para gerar o PDF.'
}

if (Test-Path $pdf) {
    Remove-Item $pdf -Force
}

& $browser --headless=new --disable-gpu --no-pdf-header-footer --virtual-time-budget=8000 `
    --print-to-pdf="$pdf" "file:///$($html -replace '\\', '/')" | Out-Null

if (-not (Test-Path $pdf)) {
    throw 'Não foi possível gerar o PDF.'
}

Write-Host "PDF gerado: $pdf"
