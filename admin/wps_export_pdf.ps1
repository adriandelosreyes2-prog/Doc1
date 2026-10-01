param(
    [Parameter(Mandatory = $true)][string]$InputPath,
    [Parameter(Mandatory = $true)][string]$OutputPath
)

$app = $null
$document = $null
try {
    $app = New-Object -ComObject Kwps.Application
    $app.Visible = $false
    $document = $app.Documents.Open($InputPath)
    $document.SaveAs($OutputPath, 17)
    Write-Output 'ok'
} finally {
    if ($document -ne $null) { $document.Close() }
    if ($app -ne $null) { $app.Quit() }
}
