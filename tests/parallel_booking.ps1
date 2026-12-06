
$target = [DateTime]::UtcNow.AddSeconds(12).Ticks

$jobs = foreach ($port in @(8000, 8001)) {

    Start-Job -ArgumentList $port, $target -ScriptBlock {

        param($port, $target)

        $baseUrl = "http://127.0.0.1:$port"

        try {

            $login = @{
                email = "ivan@example.com"
                password = "TestPass123!"
            } | ConvertTo-Json

            Invoke-WebRequest `
                -Uri "$baseUrl/login.php" `
                -Method Post `
                -ContentType "application/json" `
                -Body $login `
                -SessionVariable session `
                -UseBasicParsing `
                -ErrorAction Stop | Out-Null

            $booking = @{
                object_id = 1
                tariff_id = 1
                start_at = "2026-12-10 13:00:00"
                end_at = "2026-12-10 14:00:00"
                guest_count = 4
                contact_name = "Ivan"
                contact_email = "ivan@example.com"
                contact_phone = "+79991234567"
                comment = "Parallel booking test"
            } | ConvertTo-Json

            while ([DateTime]::UtcNow.Ticks -lt $target) {
                Start-Sleep -Milliseconds 10
            }

            $response = Invoke-WebRequest `
                -Uri "$baseUrl/bookings.php" `
                -Method Post `
                -ContentType "application/json" `
                -Body $booking `
                -WebSession $session `
                -UseBasicParsing `
                -ErrorAction Stop

            Write-Output "Port ${port}: HTTP $($response.StatusCode)"

        } catch {

            if ($_.Exception.Response) {
                $status = [int]$_.Exception.Response.StatusCode
                Write-Output "Port ${port}: HTTP $status"
            } else {
                Write-Output "Port ${port}: $($_.Exception.Message)"
            }
        }
    }
}

$jobs | Wait-Job | Out-Null
$jobs | Receive-Job
$jobs | Remove-Job
