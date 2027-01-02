<?php

use App\Livewire\Admin\MyUploads;
use App\Livewire\Admin\Uploader;
use App\Models\Chapter;
use App\Models\Series;
use App\Models\User;
use App\Publishing\ChapterUploadService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    Storage::fake('media');
    $this->series = Series::create(['title' => 'Harbor Lights', 'status' => 'ongoing', 'is_public' => true]);

    $this->staff = function (string $role, string $name): User {
        $user = User::factory()->create(['name' => $name]);
        $user->assignRole($role);

        return $user;
    };
    $this->uploader = ($this->staff)('Uploader', 'Uma Uploader');

    $this->upload = fn (User $user, string $number, string $action = 'saveDraft') => Livewire::actingAs($user)
        ->test(Uploader::class)
        ->set('seriesId', $this->series->id)
        ->set('number', $number)
        ->set('incoming', [UploadedFile::fake()->image('001.jpg', 800, 1200)])
        ->call($action)
        ->assertHasNoErrors();
});

test('an uploader lands on a page they can open after an upload', function (string $action, string $message) {
    $component = ($this->upload)($this->uploader, '1', $action);

    expect($component->effects['redirect'])->toBe(route('admin.uploads'))
        ->and(session('status'))->toBe($message);

    $this->actingAs($this->uploader)
        ->get($component->effects['redirect'])
        ->assertOk()
        ->assertSee('Harbor Lights');
})->with([
    'a draft' => ['saveDraft', 'Chapter 1 saved as a draft.'],
    'published at once' => ['publish', 'Chapter 1 published to Harbor Lights.'],
]);

test('someone who can edit series still lands on the series', function (string $role) {
    ($this->upload)(($this->staff)($role, 'Edie Editor'), '1')
        ->assertRedirect(route('admin.series.edit', $this->series));
})->with(['Editor', 'Administrator']);

test('my uploads lists only the signed-in person\'s chapters', function () {
    $other = ($this->staff)('Uploader', 'Otto Other');
    ($this->upload)($this->uploader, '1');
    ($this->upload)($other, '2', 'publish');
    $this->series->chapters()->create(['number' => 3, 'status' => 'draft']);

    $listed = fn (User $user) => Livewire::actingAs($user)->test(MyUploads::class)
        ->viewData('chapters')->pluck('number')->all();

    expect($listed($this->uploader))->toBe(['1.00'])
        ->and($listed($other))->toBe(['2.00'])
        ->and($listed(($this->staff)('Administrator', 'Ada Admin')))->toBe([]);

    // Nothing the browser can send names another person.
    expect(array_keys(Livewire::actingAs($this->uploader)->test(MyUploads::class)->snapshot['data']))
        ->toBe(['notice', 'noticeIsError', 'paginators']);
});

test('my uploads needs the upload permission and shows each state', function () {
    $this->get(route('admin.uploads'))->assertRedirect(route('login'));
    $this->actingAs(($this->staff)('Member', 'Mia Member'))->get(route('admin.uploads'))->assertForbidden();
    $this->actingAs(($this->staff)('Moderator', 'Max Moderator'))->get(route('admin.uploads'))->assertForbidden();

    $this->actingAs($this->uploader)->get(route('admin.uploads'))->assertOk()->assertSee('Nothing here yet.');

    ($this->upload)($this->uploader, '1');
    ($this->upload)($this->uploader, '2', 'publish');
    Chapter::firstWhere('number', 1)->scheduleFor(now()->addDay());
    $private = Series::create(['title' => 'Closed Harbor', 'status' => 'ongoing', 'is_public' => false]);
    $hidden = $private->chapters()->make(['number' => 7, 'status' => 'published', 'published_at' => now()]);
    $hidden->forceFill(['uploaded_by' => $this->uploader->id])->save();

    $this->actingAs($this->uploader)->get(route('admin.uploads'))
        ->assertOk()
        ->assertSeeInOrder(['Closed Harbor', 'Chapter 7', 'Published', 'Chapter 2', 'Published', 'Chapter 1', 'Scheduled'])
        ->assertSee(route('reader', [$this->series, '2']), false)
        // They could not open either of these.
        ->assertDontSee(route('reader', [$private, '7']), false)
        ->assertDontSee(route('admin.series.edit', $this->series), false);
});

test('the menu shows uploaders their own list and nothing they cannot open', function () {
    $this->actingAs($this->uploader)->get(route('admin.upload'))
        ->assertOk()
        ->assertSee('href="'.route('admin.uploads').'"', false)
        ->assertDontSee('All Series')
        ->assertDontSee('Add Series/Chapter');

    $this->actingAs(($this->staff)('Moderator', 'Max Moderator'))->get(route('admin.dashboard'))
        ->assertOk()
        ->assertDontSee(route('admin.uploads'), false);
});

test('the upload service still works without naming an uploader', function () {
    $chapter = app(ChapterUploadService::class)->store(
        $this->series, ['number' => 9], [UploadedFile::fake()->image('001.jpg', 800, 1200)], false,
    );

    expect($chapter->uploaded_by)->toBeNull();
});

test('an uploader cannot be set by mass assignment', function () {
    $chapter = $this->series->chapters()->create([
        'number' => 1, 'status' => 'draft', 'uploaded_by' => $this->uploader->id,
    ]);

    expect($chapter->fresh()->uploaded_by)->toBeNull();
});
