param(
    [string]$Php = "php"
)

$projectRoot = Split-Path -Parent $PSScriptRoot
& $Php (Join-Path $PSScriptRoot "publish-outbox.php")
$exitCode = $LASTEXITCODE
if ($exitCode -ne 0) {
    exit $exitCode
}
