<?php
// tests/api-tests.php - автоматические тесты API (комплексная проверка серверной части).
//
// Запуск (сервер должен быть запущен: php -S localhost:8000 -t public):
//     php tests/api-tests.php
//     php tests/api-tests.php http://localhost:8000     # другой адрес сервера
//
// Тест - это запрос и проверка ответа. Каждая проверка печатает PASS (прошла) или FAIL (не прошла) и пояснение.
// В начале база данных возвращается к исходному состоянию (bin/reset-db.php), поэтому тесты можно запускать сколько угодно раз.
// Код завершения 0 - все проверки прошли, 1 - есть ошибки (удобно для автоматического запуска).

declare(strict_types=1);

$base = rtrim($argv[1] ?? 'http://localhost:8000', '/');
$root = dirname(__DIR__);

// ---------------------------------------------------------------------
// Инструменты теста (ГОТОВО)
// ---------------------------------------------------------------------

// Отправляет запрос. Возвращает ['status' => 200, 'headers' => [...], 'json' => [...], 'body' => '...'].
function call(string $method, string $path, ?array $body = null, ?string $token = null, ?string $rawBody = null): array
{
    global $base;
    $headers = ['Accept: application/json'];
    if ($token !== null) {
        $headers[] = 'Authorization: Bearer ' . $token;
    }
    $content = $rawBody ?? ($body !== null ? json_encode($body, JSON_UNESCAPED_UNICODE) : null);
    if ($content !== null) {
        $headers[] = 'Content-Type: application/json';
    }
    $context = stream_context_create(['http' => [
        'method' => $method, 'header' => implode("\r\n", $headers), 'content' => $content ?? '',
        'ignore_errors' => true,                           // коды 4xx и 5xx - это тоже ответ, а не сбой
        'timeout' => 10,
    ]]);
    $text = @file_get_contents($base . $path, false, $context);
    if ($text === false) {
        fwrite(STDERR, "Не удалось подключиться к $base. Запущен ли сервер (php -S localhost:8000 -t public)?\n");
        exit(2);
    }
    $status = 0;
    $responseHeaders = [];
    foreach ($http_response_header as $line) {
        if (preg_match('#^HTTP/\S+\s+(\d+)#', $line, $m)) {
            $status = (int) $m[1];
        } elseif (str_contains($line, ':')) {
            [$name, $value] = explode(':', $line, 2);
            $responseHeaders[strtolower(trim($name))] = trim($value);
        }
    }
    return ['status' => $status, 'headers' => $responseHeaders, 'json' => json_decode($text, true), 'body' => $text];
}

// Входит в систему и возвращает токен.
function login(string $email, string $password = '123456'): string
{
    $r = call('POST', '/api/auth/login', ['email' => $email, 'password' => $password]);
    return $r['json']['token'] ?? '';
}

$passed = 0;
$failed = 0;

// Одна проверка: $ok - условие, $name - что проверяем, $details - что получили (печатается при ошибке).
function check(string $name, bool $ok, string $details = ''): void
{
    global $passed, $failed;
    if ($ok) {
        $passed++;
        echo "  \033[32mPASS\033[0m  $name\n";
    } else {
        $failed++;
        echo "  \033[31mFAIL\033[0m  $name" . ($details !== '' ? "  ($details)" : '') . "\n";
    }
}

// Проверка кода ответа: expectStatus('POST /api/tasks без токена', 401, $response)
function expectStatus(string $name, int $expected, array $r): void
{
    check($name . ' - ' . $expected, $r['status'] === $expected, 'получен код ' . $r['status']);
}

function section(string $title): void
{
    echo "\n$title\n";
}

// Список записей из ответа. Если сервер ответил ошибкой (объект {"error": ...}), вернёт пустой массив,
// чтобы тест просто не прошёл, а не завершился аварийно.
function rows(array $r): array
{
    return is_array($r['json']) && array_is_list($r['json']) ? $r['json'] : [];
}

$devNull = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
$reset = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/bin/reset-db.php') . ' > ' . $devNull;
passthru($reset, $resetCode);
if ($resetCode !== 0) exit($resetCode);

define('BASE_PATH', $root);
define('APP_PATH', $root . '/app');
require APP_PATH . '/autoload.php';
require APP_PATH . '/helpers.php';

section('Вход и сессия');
$r = call('POST','/api/auth/login',['email'=>'ilia@example.com','password'=>'123456']);
expectStatus('вход администратора',200,$r);
$admin = $r['json']['token'] ?? '';
check('токен из 64 символов',strlen($admin)===64);
check('выдан срок действия',isset($r['json']['expires_at']));
check('роль администратора',($r['json']['user']['role']??'')==='admin');
check('в ответе нет хеша',!str_contains($r['body'],'password_hash'));
$org = login('anna@example.com');
check('вход организатора',$org!=='');
expectStatus('неверный пароль',401,call('POST','/api/auth/login',['email'=>'ilia@example.com','password'=>'wrong']));
expectStatus('неизвестный адрес',401,call('POST','/api/auth/login',['email'=>'test@example.com','password'=>'123456']));
expectStatus('пустая форма входа',422,call('POST','/api/auth/login',[] ,rawBody:'{}'));
expectStatus('битый JSON',400,call('POST','/api/auth/login',rawBody:'{"email":'));
expectStatus('массив вместо объекта',400,call('POST','/api/auth/login',rawBody:'[]'));
foreach (['/api/auth/me','/api/bookings','/api/rooms','/api/users'] as $path) {
    expectStatus('без токена '.$path,401,call('GET',$path));
}
expectStatus('недействительный токен',401,call('GET','/api/auth/me',token:'bad'));
$r = call('GET','/api/auth/me',token:$admin);
expectStatus('текущая сессия',200,$r);
check('me не выдаёт хеш',!str_contains($r['body'],'password_hash'));

section('Список и поиск');
$r = call('GET','/api/bookings?sort=-id',token:$org);
expectStatus('список доступен организатору',200,$r);
check('шесть исходных заявок',count(rows($r))===6);
check('новые сверху',(rows($r)[0]['id']??null)===6);
check('формат даты для формы',str_contains(rows($r)[0]['starts_at']??'','T'));
check('ответ JSON',str_contains($r['headers']['content-type']??'','application/json'));
$r = call('GET','/api/bookings?status=confirmed',token:$admin);
check('фильтр статуса',count(rows($r))===3 && array_unique(array_column(rows($r),'status'))===['confirmed']);
$r = call('GET','/api/bookings?q='.rawurlencode('семинар'),token:$admin);
check('поиск без учёта регистра',array_column(rows($r),'id')===[2]);
$r = call('GET','/api/bookings?q='.rawurlencode("кавычка'"),token:$admin);
check('кавычка обрабатывается как текст',$r['status']===200 && $r['json']===[]);
expectStatus('проверка сортировки',422,call('GET','/api/bookings?sort=unknown',token:$admin));
expectStatus('неверный фильтр',422,call('GET','/api/bookings?status=no',token:$admin));
check('фильтр помещения',count(rows(call('GET','/api/bookings?room_id=1',token:$org)))===2);
check('вложенный список помещения',count(rows(call('GET','/api/rooms/2/bookings',token:$org)))===2);
expectStatus('помещение есть',200,call('GET','/api/rooms/1',token:$org));
expectStatus('помещение отсутствует',404,call('GET','/api/rooms/999',token:$org));
$r = call('GET','/api/rooms?starts_at=2027-01-12T10:00&ends_at=2027-01-12T11:00',token:$org);
check('на занятый период нет свободных',$r['status']===200 && $r['json']===[]);
$r = call('GET','/api/rooms?starts_at=2027-01-12T11:00&ends_at=2027-01-12T12:00',token:$org);
check('соседний интервал свободен',count(rows($r))===3);
expectStatus('неверный период',422,call('GET','/api/rooms?starts_at=bad',token:$org));

section('Создание, изменение и удаление');
$data = ['room_id'=>1,'title'=>'Проверка брони','starts_at'=>'2027-01-12T11:00','ends_at'=>'2027-01-12T12:00'];
$r = call('POST','/api/bookings',['title'=>'']+$data,$org);
expectStatus('ошибка данных заявки',422,$r);
check('ошибка привязана к полю',isset($r['json']['errors']['title']));
expectStatus('несуществующее помещение',422,call('POST','/api/bookings',['room_id'=>999]+$data,$org));
expectStatus('пересечение времени',409,call('POST','/api/bookings',['starts_at'=>'2027-01-12T10:30']+$data,$org));
$r = call('POST','/api/bookings',['user_id'=>2,'status'=>'confirmed']+$data,$org);
expectStatus('организатор создаёт заявку',201,$r);
$id = $r['json']['id'] ?? 0;
check('заголовок Location',($r['headers']['location']??'')==='/api/bookings/'.$id);
check('автор берётся из токена',($r['json']['user_id']??null)===1);
check('новая заявка ждёт подтверждения',($r['json']['status']??'')==='new');
expectStatus('запись доступна',200,call('GET',"/api/bookings/$id",token:$org));
expectStatus('организатор не может править',403,call('PATCH',"/api/bookings/$id",['status'=>'confirmed'],$org));
expectStatus('организатор не может удалить',403,call('DELETE',"/api/bookings/$id",token:$org));
$r = call('PATCH',"/api/bookings/$id",['status'=>'confirmed'],$admin);
expectStatus('администратор подтверждает',200,$r);
check('PATCH сохраняет название',($r['json']['title']??'')===$data['title']);
expectStatus('PUT заменяет данные',200,call('PUT',"/api/bookings/$id",['status'=>'confirmed','title'=>'Новая тема']+$data,$admin));
expectStatus('метод не разрешён',405,call('DELETE','/api/bookings',token:$admin));
$r = call('DELETE',"/api/bookings/$id",token:$admin);
expectStatus('администратор удаляет',204,$r);
check('204 без тела',$r['body']==='');
expectStatus('после удаления записи нет',404,call('GET',"/api/bookings/$id",token:$admin));

section('Роли и ограничения БД');
$room = ['name'=>'Малый зал','capacity'=>12,'floor'=>1];
expectStatus('организатор не создаёт помещения',403,call('POST','/api/rooms',$room,$org));
$r = call('POST','/api/rooms',$room,$admin);
expectStatus('администратор создаёт помещение',201,$r);
$roomId = $r['json']['id'] ?? 0;
expectStatus('обновление помещения',200,call('PATCH',"/api/rooms/$roomId",['capacity'=>14],$admin));
expectStatus('повтор имени помещения',409,call('POST','/api/rooms',$room,$admin));
expectStatus('помещение с заявками не удалить',409,call('DELETE','/api/rooms/1',token:$admin));
expectStatus('удаление свободного помещения',204,call('DELETE',"/api/rooms/$roomId",token:$admin));
$newUser = ['name'=>'Мария Тестова','email'=>'maria@example.com','role'=>'organizer','password'=>'123456'];
expectStatus('организатор не создаёт пользователей',403,call('POST','/api/users',$newUser,$org));
$r = call('POST','/api/users',$newUser,$admin);
expectStatus('администратор создаёт пользователя',201,$r);
check('хеш не попадает в карточку',!str_contains($r['body'],'password_hash'));
$userId = $r['json']['id'] ?? 0;
expectStatus('изменение пользователя',200,call('PATCH',"/api/users/$userId",['name'=>'Мария Смирнова'],$admin));
expectStatus('список пользователей',200,call('GET','/api/users',token:$admin));
check('пароли реально хешированы',password_verify('123456',(new App\Models\UserRepository())->find($userId)['password_hash']??''));
expectStatus('ссылка на автора защищена',409,call('DELETE','/api/users/1',token:$admin));
expectStatus('администратор удаляет пользователя',204,call('DELETE',"/api/users/$userId",token:$admin));

section('Выход и истечение срока');
expectStatus('выход',204,call('POST','/api/auth/logout',token:$org));
expectStatus('токен отозван',401,call('GET','/api/auth/me',token:$org));
App\Core\Database::connection()->exec("UPDATE auth_tokens SET expires_at=now() - interval '1 minute'");
expectStatus('просроченный токен',401,call('GET','/api/auth/me',token:$admin));


section('Кеш Redis');
$admin = login('ilia@example.com');
$cache = App\Core\Cache::redis();
if ($cache === null) {
    check('Redis доступен', false);
} else {
    App\Core\Cache::flushApp();
    function cacheStatus(string $path, string $token): array
    {
        $r = call('GET',$path,token:$token);
        return [$r['headers']['x-cache'] ?? '', $r['json']];
    }

    $roomsPath = '/api/rooms';
    $listPath = '/api/bookings?status=new&sort=-id&limit=10';
    $cardPath = '/api/bookings/1';
    $reportPath = '/api/reports/rooms';
    foreach ([$roomsPath,$listPath,$cardPath,$reportPath] as $path) {
        [$first,$data] = cacheStatus($path,$admin);
        [$second,$again] = cacheStatus($path,$admin);
        check('первое чтение MISS '.$path,$first==='MISS');
        check('второе чтение HIT '.$path,$second==='HIT' && $data===$again);
    }
    $ttl = $cache->ttl('rooms:all:' . App\Core\Cache::version('rooms:v'));
    check('TTL справочника с разбросом',$ttl > 0 && $ttl <= 345);
    App\Core\Cache::set('test:ttl', ['valid'=>true], 1);
    sleep(2);
    check('Redis удаляет ключ по TTL',App\Core\Cache::get('test:ttl')===null);
    check('другой статус даёт другой ключ',cacheStatus('/api/bookings?status=confirmed&sort=-id&limit=10',$admin)[0]==='MISS');
    check('другой лимит даёт другой ключ',cacheStatus('/api/bookings?status=new&sort=-id&limit=1',$admin)[0]==='MISS');

    $created = call('POST','/api/bookings',[
        'title'=>'Проверка кеша','room_id'=>1,
        'starts_at'=>'2027-01-12T11:00','ends_at'=>'2027-01-12T12:00'
    ],$admin);
    $id = $created['json']['id'] ?? 0;
    [$mode,$items] = cacheStatus($listPath,$admin);
    check('POST обновил список',$created['status']===201 && $mode==='MISS' && ($items[0]['id']??null)===$id);
    check('POST обновил отчёт',cacheStatus($reportPath,$admin)[0]==='MISS');
    $path = '/api/bookings/'.$id;
    cacheStatus($path,$admin);
    $changed = call('PATCH',$path,['title'=>'Проверка обновления'],$admin);
    [$mode,$item] = cacheStatus($path,$admin);
    check('PATCH обновил карточку',$changed['status']===200 && $mode==='MISS' && ($item['title']??'')==='Проверка обновления');
    check('PATCH обновил список',cacheStatus($listPath,$admin)[0]==='MISS');
    check('PATCH сохранил кеш другой карточки',cacheStatus($cardPath,$admin)[0]==='HIT');
    call('DELETE',$path,token:$admin);
    expectStatus('после DELETE карточки нет',404,call('GET',$path,token:$admin));
    [$mode,$items] = cacheStatus($listPath,$admin);
    check('DELETE обновил список',$mode==='MISS' && !in_array($id,array_column($items,'id'),true));
    check('DELETE обновил отчёт',cacheStatus($reportPath,$admin)[0]==='MISS');
    call('PATCH','/api/rooms/1',['name'=>'Переговорная 201 (тест)'],$admin);
    [$mode,$items] = cacheStatus($roomsPath,$admin);
    check('правка помещения обновила справочник',$mode==='MISS' && $items[0]['name']==='Переговорная 201 (тест)');
    check('правка помещения обновила отчёт',cacheStatus($reportPath,$admin)[0]==='MISS');
    check('разные права сохранены',call('GET',$reportPath,token:login('anna@example.com'))['status']===403);

    $context = stream_context_create(['http'=>[
        'header'=>"Authorization: Bearer $admin\r\nX-Cache-Mode: off\r\n",'ignore_errors'=>true,
    ]]);
    $body = file_get_contents($base . $roomsPath, false, $context);
    check('обход кеша по заголовку',preg_grep('/^X-Cache: BYPASS$/i',$http_response_header)!==[] && count(json_decode($body,true))===3);
    check('обход кеша не сбрасывает ключ',cacheStatus($roomsPath,$admin)[0]==='HIT');
}



section('Очередь и фоновые операции');
$admin=login('ilia@example.com');
$other=login('vera@example.com');
$organizer=login('anna@example.com');
App\Core\Queue::flush();

function runWorker(): string
{
    global $root;
    $process = proc_open([PHP_BINARY, $root.'/bin/worker.php', '--until-empty'],
        [1=>['pipe','w'], 2=>['pipe','w']], $pipes, $root,
        array_merge(getenv(), ['NOTIFY_SECONDS'=>'0', 'REPORT_SECONDS'=>'0', 'QUEUE_BACKOFF'=>'0']));
    if (!is_resource($process)) throw new RuntimeException('Не удалось запустить воркер');
    $log = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    if (proc_close($process) !== 0) throw new RuntimeException($log);
    return $log;
}

$r=call('PATCH','/api/bookings/1',['title'=>'Правка названия'],$admin);
check('редактирование названия не ставит задачу',$r['status']===200 && App\Core\Queue::stats()['waiting']===0);
$r=call('PATCH','/api/bookings/1',['status'=>'cancelled'],$admin);
$jobId=$r['headers']['x-job-id']??'';
check('смена статуса вернула X-Job-Id',$r['status']===200 && strlen($jobId)===16);
check('до запуска воркера ждёт одна задача',App\Core\Queue::stats()['waiting']===1);
check('до воркера уведомления нет',rows(call('GET','/api/notifications',token:$other))===[]);
$job=json_decode(App\Core\Queue::redis()->lIndex('queue:default',-1),true);
check('в задаче есть номер заявки и автор',$job['id']===$jobId && $job['payload']['booking_id']===1 && $job['payload']['actor_id']===2);
$r=call('GET','/api/queue/stats',token:$admin);
check('метрики показывают ожидание и возраст',$r['status']===200 && $r['json']['waiting']===1 && is_int($r['json']['oldest_waiting_seconds']));
expectStatus('организатор не видит метрики',403,call('GET','/api/queue/stats',token:$organizer));
runWorker();
$notes=rows(call('GET','/api/notifications',token:$other));
check('воркер записал уведомление по заявке',count($notes)===1 && str_contains($notes[0]['message'],'Правка названия'));
check('автор не получил собственное уведомление',rows(call('GET','/api/notifications',token:$admin))===[]);
App\Jobs\Jobs::run($job);
check('повтор задания не дублирует уведомление',count(rows(call('GET','/api/notifications',token:$other)))===1);
check('задача подтверждена и очередь пуста',App\Core\Queue::stats()['waiting']===0 && App\Core\Queue::stats()['processing']===0);

expectStatus('организатор не заказывает отчёт',403,call('POST','/api/reports',[],$organizer));
$r=call('POST','/api/reports',[],$admin);
$id=$r['json']['id']??0;
expectStatus('отчёт принят',202,$r);
check('отчёт ждёт и выдан Location',$r['json']['status']==='queued' && ($r['headers']['location']??'')==="/api/reports/$id");
expectStatus('готового файла пока нет',409,call('GET',"/api/reports/$id/download",token:$admin));
expectStatus('организатор не читает чужой отчёт',403,call('GET',"/api/reports/$id",token:$organizer));
runWorker();
$r=call('GET',"/api/reports/$id",token:$admin);
check('воркер сформировал отчёт по трём помещениям',$r['json']['status']==='done' && $r['json']['rows_count']===3);
$csv=call('GET',"/api/reports/$id/download",token:$other);
check('второй администратор скачивает CSV',$csv['status']===200 && str_starts_with($csv['body'],"\xEF\xBB\xBFroom_id;room_name;total;confirmed"));
check('CSV содержит помещение с кириллицей',str_contains($csv['body'],'Конференц-зал'));
(new App\Jobs\ReportJob())->handle(['report_id'=>$id],'repeat',2);
$r=call('GET',"/api/reports/$id/download",token:$admin);
check('повтор отчёта сохраняет тот же файл',$r['body']===$csv['body']);

App\Core\Queue::push('demo',['seconds'=>0,'fail'=>true]);
$log=runWorker();
$dead=App\Core\Queue::dead();
check('три ошибки отправили задачу в dead',count($dead)===1 && $dead[0]['attempts']===3);
check('после последней попытки нет отложенных задач',App\Core\Queue::stats()['delayed']===0);
App\Core\Queue::push('demo',['seconds'=>0]);
App\Core\Queue::reserve('default',1);
check('взятая задача хранится в processing',App\Core\Queue::stats()['processing']===1);
$log=runWorker();
check('воркер вернул задачу при запуске',str_contains($log,'возвращено в очередь') && App\Core\Queue::stats()['processing']===0);


echo "\nИтого: $passed прошло, $failed не прошло\n";
passthru($reset, $resetCode);
exit($failed === 0 && $resetCode === 0 ? 0 : 1);

