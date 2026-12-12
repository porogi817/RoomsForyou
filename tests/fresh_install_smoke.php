<?php
// CLI only. Run against TWO local PHP servers connected to the same fresh test DB.
// This test creates demonstration accounts and orders. No real credentials required.
if (PHP_SAPI !== 'cli') { exit(1); }
require_once __DIR__ . '/../config/database.php';

function check(bool $ok, string $label): void {
    if (!$ok) { throw new RuntimeException($label); }
    echo "PASS: $label\n";
}

function handle(string $base, string $path, string $method = 'GET', ?array $body = null, ?string $cookie = null) {
    $ch = curl_init($base . $path);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_HTTPHEADER => ['Accept: application/json', 'Content-Type: application/json'],
        CURLOPT_PROXY => '',
    ]);
    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }
    if ($cookie !== null) {
        curl_setopt($ch, CURLOPT_COOKIE, $cookie);
    }
    return $ch;
}

function decodeResponse($ch, $raw): array {
    if ($raw === false || curl_errno($ch)) {
        throw new RuntimeException('HTTP transport error: ' . curl_error($ch));
    }
    return [
        'code' => (int) curl_getinfo($ch, CURLINFO_HTTP_CODE),
        'json' => json_decode($raw, true, 512, JSON_THROW_ON_ERROR),
    ];
}

function request(string $base, string $path, string $method = 'GET', ?array $body = null, ?string $cookie = null): array {
    $ch = handle($base, $path, $method, $body, $cookie);
    try { return decodeResponse($ch, curl_exec($ch)); }
    finally { curl_close($ch); }
}

function expect(array $response, int $code, string $label): array {
    $actual = $response['code'];
    $json = $response['json'];
    check($actual === $code && ($json['success'] ?? null) === ($code < 400),
        "$label | expected $code, actual $actual" . ($actual !== $code ? ' | ' . ($json['message'] ?? '') : ''));
    return $json;
}

function login(string $base, string $email, string $password): string {
    $ch = handle($base, '/login.php', 'POST', ['email' => $email, 'password' => $password]);
    $cookie = '';
    curl_setopt($ch, CURLOPT_HEADERFUNCTION, function ($ch, $line) use (&$cookie) {
        if (preg_match('/^Set-Cookie:\s*(ROOMSFORYOU_SESSION=[^;\r\n]+)/i', $line, $match)) {
            $cookie = $match[1];
        }
        return strlen($line);
    });
    try {
        $json = expect(decodeResponse($ch, curl_exec($ch)), 200, "Login $email");
        check($cookie !== '' && $json['data']['email'] === $email, 'Session cookie and identity');
        return $cookie;
    } finally { curl_close($ch); }
}

function slots(string $base, int $id, string $date, array $times, string $status): void {
    $json = expect(request($base, "/availability.php?object_id=$id&date=$date"), 200, 'Availability');
    $map = array_column($json['data']['slots'], 'status', 'start_time');
    foreach ($times as $time) {
        check(($map[$time] ?? null) === $status, "$time is $status");
    }
}

try {
    if (!extension_loaded('curl') || !extension_loaded('pdo_mysql')) {
        throw new RuntimeException('PHP extensions curl and pdo_mysql are required.');
    }
    $db = getenv('ROOMSFORYOU_DB_NAME');
    if (!$db || !preg_match('/^roomsforyou_verify_[0-9]+$/D', $db)) {
        throw new RuntimeException('Set ROOMSFORYOU_DB_NAME to a new roomsforyou_verify_<digits> database.');
    }
    $pdo = getDatabase();
    check($pdo->query('SELECT DATABASE()')->fetchColumn() === $db, "Isolated database: $db");
    $expectedTables = ['roles','users','categories','objects','tariffs','schedules','time_blocks','bookings','booking_status_history','action_logs'];
    $actualTables = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
    sort($expectedTables); sort($actualTables);
    check($expectedTables === $actualTables, 'All 10 tables exist');
    foreach (['roles'=>2,'categories'=>6,'objects'=>6,'tariffs'=>6,'schedules'=>42,'users'=>0,'bookings'=>0,'time_blocks'=>0,'booking_status_history'=>0,'action_logs'=>0] as $table=>$count) {
        check((int)$pdo->query("SELECT COUNT(*) FROM `$table`")->fetchColumn() === $count, "Initial $table: $count rows");
    }
    $room = $pdo->query("SELECT o.id, t.id AS tariff_id, t.price_per_hour FROM objects o JOIN tariffs t ON t.object_id=o.id WHERE o.name='Green Room' AND t.name='Стандартный'")->fetch();
    check((bool)$room && (float)$room['price_per_hour'] === 800.0, 'Green Room tariff: 800 RUB/h');
    $objectId = (int)$room['id']; $tariffId = (int)$room['tariff_id'];
    $date = (new DateTimeImmutable('tomorrow', new DateTimeZone('Europe/Moscow')))->format('Y-m-d');
    $baseA = 'http://127.0.0.1:8010'; $baseB = 'http://127.0.0.1:8011';
    expect(request($baseA, '/health.php'), 200, 'Server A health');
    expect(request($baseB, '/health.php'), 200, 'Server B health');
    foreach (['objects','categories','tariffs'] as $name) {
        $j = expect(request($baseA, "/$name.php"), 200, "Public $name");
        check(count($j['data'][$name]) === 6, "Six $name");
    }
    $j = expect(request($baseA, "/schedules.php?object_id=$objectId"), 200, 'Weekly schedule');
    check(count($j['data']['schedules']) === 7, 'Seven working days');
    $j = expect(request($baseA, "/availability.php?object_id=$objectId&date=$date"), 200, 'Initial availability');
    check($j['data']['available_slots'] === 24, 'All 24 slots free');

    $suffix = bin2hex(random_bytes(5));
    $emailA = "verify-a-$suffix@example.com"; $emailB = "verify-b-$suffix@example.com";
    $password = 'Demo!' . bin2hex(random_bytes(12));
    foreach ([[$baseA,$emailA,'Test User A'],[$baseB,$emailB,'Test User B']] as [$base,$email,$name]) {
        $j = expect(request($base, '/register.php', 'POST', ['full_name'=>$name,'email'=>$email,'phone'=>'+79991234567','password'=>$password]), 201, "Registration $email");
        $stmt = $pdo->prepare('SELECT id FROM users WHERE email = ?'); $stmt->execute([$email]);
        check((int)$stmt->fetchColumn() === (int)$j['data']['id'], 'User created in the isolated database');
    }
    $cookieA = login($baseA,$emailA,$password); $cookieB = login($baseB,$emailB,$password);
    $make = function(string $email, string $name, string $start, string $end) use ($objectId,$tariffId,$date): array {
        return ['object_id'=>$objectId,'tariff_id'=>$tariffId,'start_at'=>"$date $start:00",'end_at'=>"$date $end:00",'guest_count'=>4,'contact_name'=>$name,'contact_email'=>$email,'contact_phone'=>'+79991234567','comment'=>'Fresh clone smoke test'];
    };
    $bodyA = $make($emailA,'Test User A','10:00','11:00');
    $j = expect(request($baseA,'/bookings.php','POST',$bodyA,$cookieA),201,'Create booking');
    $id = (int)$j['data']['id'];
    check((float)$j['data']['total_price'] === 800.0 && $j['data']['status'] === 'confirmed', 'Price 800 RUB and confirmed status');
    slots($baseA,$objectId,$date,['10:00','10:30'],'booked');
    expect(request($baseB,"/booking_details.php?id=$id",'GET',null,$cookieB),404,'Other user cannot view booking');
    expect(request($baseB,'/cancel_booking.php','POST',['booking_id'=>$id],$cookieB),404,'Other user cannot cancel booking');
    expect(request($baseA,"/booking_details.php?id=$id",'GET',null,$cookieA),200,'Owner can view booking');
    $j = expect(request($baseB,'/bookings.php','POST',$make($emailB,'Test User B','10:30','11:30'),$cookieB),409,'Overlap rejected');
    check($j['message'] === 'Выбранное время уже забронировано','Correct conflict reason');
    $j = expect(request($baseB,'/bookings.php','POST',$make($emailB,'Test User B','11:00','12:00'),$cookieB),201,'Adjacent booking allowed');
    $adjacentId = (int)$j['data']['id'];
    $j = expect(request($baseA,'/cancel_booking.php','POST',['booking_id'=>$id],$cookieA),200,'Owner cancels booking');
    check($j['data']['status'] === 'cancelled','Cancelled status');
    slots($baseA,$objectId,$date,['10:00','10:30'],'available');
    slots($baseA,$objectId,$date,['11:00','11:30'],'booked');
    $j = expect(request($baseA,'/bookings.php','POST',$bodyA,$cookieA),201,'Freed slot can be booked again');
    $repeatId = (int)$j['data']['id'];
    $j = expect(request($baseA,"/booking_details.php?id=$id",'GET',null,$cookieA),200,'Cancelled booking history');
    check(array_column($j['data']['history'],'new_status') === ['confirmed','cancelled'],'Status history persisted');

    // Two distinct sessions, two independent PHP processes, one time interval.
    $handles = [handle($baseA,'/bookings.php','POST',$make($emailA,'Test User A','13:00','14:00'),$cookieA), handle($baseB,'/bookings.php','POST',$make($emailB,'Test User B','13:00','14:00'),$cookieB)];
    $multi = curl_multi_init();
    try {
        foreach ($handles as $h) { curl_multi_add_handle($multi,$h); }
        do {
            $rc = curl_multi_exec($multi,$running);
            if ($rc !== CURLM_OK) { throw new RuntimeException('curl_multi_exec failed'); }
            if ($running && curl_multi_select($multi,1.0) === -1) { usleep(1000); }
        } while ($running);
        $results = [];
        foreach ($handles as $i=>$h) {
            $r = decodeResponse($h,curl_multi_getcontent($h));
            $results[] = $r;
            echo 'Parallel request ' . ($i+1) . ': HTTP ' . $r['code'] . "\n";
        }
    } finally {
        foreach ($handles as $h) { curl_multi_remove_handle($multi,$h); curl_close($h); }
        curl_multi_close($multi);
    }
    $codes = array_column($results,'code'); sort($codes);
    check($codes === [201,409],'Parallel responses: one 201 and one 409');
    $winnerIndex = $results[0]['code'] === 201 ? 0 : 1;
    $winner = $results[$winnerIndex]['json']['data'];
    $loser = $results[1-$winnerIndex]['json'];
    check($loser['success'] === false && $loser['message'] === 'Выбранное время уже забронировано','Parallel loser rejected for overlap');
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM bookings WHERE object_id=? AND start_at=? AND end_at=? AND status IN ('pending','confirmed')");
    $stmt->execute([$objectId,"$date 13:00:00","$date 14:00:00"]);
    check((int)$stmt->fetchColumn() === 1,'Exactly one active parallel booking in database');
    $conflicts = $pdo->query("SELECT COUNT(*) FROM bookings a JOIN bookings b ON a.object_id=b.object_id AND a.id<b.id AND a.start_at<b.end_at AND a.end_at>b.start_at WHERE a.status IN ('pending','confirmed') AND b.status IN ('pending','confirmed')")->fetchColumn();
    check((int)$conflicts === 0,'No overlapping active bookings in database');
    foreach ([[$baseA,$cookieA,$repeatId],[$baseB,$cookieB,$adjacentId],[$winnerIndex===0?$baseA:$baseB,$winnerIndex===0?$cookieA:$cookieB,(int)$winner['id']]] as [$base,$cookie,$bookingId]) {
        expect(request($base,'/cancel_booking.php','POST',['booking_id'=>$bookingId],$cookie),200,'Cleanup test booking');
    }
    check((int)$pdo->query("SELECT COUNT(*) FROM bookings WHERE status IN ('pending','confirmed')")->fetchColumn() === 0,'No active test bookings remain');
    foreach (['register'=>2,'booking_create'=>4,'booking_cancel'=>4] as $action=>$count) {
        $stmt=$pdo->prepare('SELECT COUNT(*) FROM action_logs WHERE action_type=? AND result=\'success\''); $stmt->execute([$action]);
        check((int)$stmt->fetchColumn()===$count,"Audit $action: $count rows");
    }
    echo "\nALL CHECKS PASSED. Date: $date. Database: $db\n";
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, "\nFAIL: " . $e->getMessage() . "\nUse a new empty verification database before repeating the test.\n");
    exit(1);
}
