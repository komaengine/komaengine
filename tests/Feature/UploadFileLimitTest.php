<?php

use App\Engine\Settings\Settings;
use App\Models\ApiToken;
use App\Models\Chapter;
use App\Models\Series;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

// A real PHP web server, because PHP itself drops the files before Laravel
// sees the request. The Docker image sets max_file_uploads = 100
// (docker/php/php.ini); PHP's own default, common on shared hosting, is 20.
test('an API upload with more pages than max_file_uploads is refused, not cut short', function (int $limit, int $pages) {
    $database = tempnam(sys_get_temp_dir(), 'limit-db');
    config(['database.connections.limit' => ['driver' => 'sqlite', 'database' => $database, 'foreign_key_constraints' => true]]);
    config(['database.default' => 'limit']);
    DB::purge('limit');
    Artisan::call('migrate', ['--force' => true, '--database' => 'limit']);
    $this->seed(RolePermissionSeeder::class);
    $user = User::factory()->create();
    $user->assignRole('Uploader');
    $series = Series::create(['title' => 'Limit', 'slug' => 'limit', 'status' => 'ongoing', 'reading_direction' => 'rtl', 'content_rating' => 'safe', 'is_public' => true]);
    app(Settings::class)->set('installed_at', now()->toIso8601String());
    $token = ApiToken::issue($user, 'Limit')['plain_text_token'];

    // public/index.php, and a suppressed warning such as a missing .env file
    // gives: PHP then forgets the one about the files.
    $front = tempnam(sys_get_temp_dir(), 'limit-front');
    file_put_contents($front, sprintf(<<<'PHP'
        <?php
        require %s;
        $app = require %s;
        @file_get_contents('/missing/.env');
        $app->handleRequest(Illuminate\Http\Request::capture());
        PHP, var_export(base_path('vendor/autoload.php'), true), var_export(base_path('bootstrap/app.php'), true)));

    $port = 8000 + $limit;
    $server = new Process([PHP_BINARY, '-d', "max_file_uploads={$limit}", '-d', 'display_errors=0', '-d', 'display_startup_errors=0', '-d', 'post_max_size=64M', '-d', 'memory_limit=512M',
        '-S', "127.0.0.1:{$port}", '-t', public_path(), $front],
        public_path(), ['DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $database, 'APP_ENV' => 'testing', 'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'LOG_CHANNEL' => 'stderr']);
    $server->start();
    for ($i = 0; $i < 50 && ! @fsockopen('127.0.0.1', $port); $i++) {
        usleep(100000);
    }

    ob_start();
    imagejpeg(imagecreatetruecolor(40, 60));
    $image = ob_get_clean();
    $boundary = 'komaboundary';
    $body = "--{$boundary}\r\nContent-Disposition: form-data; name=\"chapters[0][number]\"\r\n\r\n1\r\n";
    for ($page = 1; $page <= $pages; $page++) {
        $body .= "--{$boundary}\r\nContent-Disposition: form-data; name=\"chapters[0][pages][]\"; filename=\"{$page}.jpg\"\r\nContent-Type: image/jpeg\r\n\r\n{$image}\r\n";
    }
    $body .= "--{$boundary}--\r\n";
    $curl = curl_init("http://127.0.0.1:{$port}/api/v1/series/limit/chapters/bulk");
    curl_setopt_array($curl, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => [
        "Authorization: Bearer {$token}", 'Accept: application/json', "Content-Type: multipart/form-data; boundary={$boundary}",
    ]]);
    $response = curl_exec($curl);
    $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    $server->stop();
    $stored = Chapter::query()->withCount('pages')->first()?->pages_count;
    @unlink($database);
    @unlink($front);

    if ($pages > $limit) {
        expect([$status, $stored])->toBe([422, null])
            ->and(json_decode((string) $response, true)['errors']['chapters'][0])
            ->toStartWith("This server accepts {$limit} files in one request");
    } else {
        expect([$status, $stored])->toBe([201, $pages]);
    }
})->with([
    'the PHP default, one over' => [20, 21],
    'the Docker image, twenty over' => [100, 120],
    'exactly the limit' => [22, 22],
    'within the limit' => [23, 15],
]);
