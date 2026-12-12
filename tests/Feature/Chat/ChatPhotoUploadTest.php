<?php

namespace Tests\Feature\Chat;

use App\AiFunctionStatus;
use App\Exceptions\ReceiptImageException;
use App\Livewire\Chat;
use App\Models\AiFunctionLog;
use App\Models\Category;
use App\Models\ChatMessage;
use App\Models\User;
use App\Services\Ai\ChatAssistant;
use App\Services\Ai\ReceiptImagePreparer;
use App\TransactionType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Support\FakesClaude;
use Tests\TestCase;

class ChatPhotoUploadTest extends TestCase
{
    use FakesClaude, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        Storage::fake('local');
    }

    public function test_can_send_a_photo_without_text_and_it_triggers_tambah_transaksi(): void
    {
        $user = User::factory()->create();
        $category = Category::factory()->create(['user_id' => $user->id, 'type' => TransactionType::Pengeluaran]);

        $this->fakeClaudeToolUse('tambah_transaksi', [
            'items' => [[
                'type' => 'pengeluaran', 'category_id' => $category->id, 'amount' => 51000,
                'description' => 'Warung Kopi Senja', 'transaction_date' => '2026-11-02',
            ]],
        ]);

        $photo = UploadedFile::fake()->image('struk.jpg');

        Livewire::actingAs($user)->test(Chat::class)
            ->set('photo', $photo)
            ->call('sendMessage')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('transactions', [
            'user_id' => $user->id, 'category_id' => $category->id, 'amount' => 51000, 'source' => 'chat',
        ]);
    }

    public function test_photo_is_stored_on_the_private_disk_and_attached_to_the_user_message(): void
    {
        $user = User::factory()->create();

        $this->fakeClaudeText('Baik, saya catat.');

        $photo = UploadedFile::fake()->image('struk.jpg');

        Livewire::actingAs($user)->test(Chat::class)
            ->set('message', 'tolong catat ini')
            ->set('photo', $photo)
            ->call('sendMessage');

        $userMessage = ChatMessage::where('user_id', $user->id)->where('role', 'user')->first();

        $this->assertNotNull($userMessage->attachment);
        $this->assertSame('receipt_photo', $userMessage->attachment['type']);

        $this->assertArrayNotHasKey('url', $userMessage->attachment);
        Storage::disk('local')->assertExists($userMessage->attachment['path']);
        Storage::disk('public')->assertMissing($userMessage->attachment['path']);
    }

    public function test_sends_image_content_block_to_claude(): void
    {
        $user = User::factory()->create();

        $this->fakeClaudeText('Baik.');

        $photo = UploadedFile::fake()->image('struk.jpg');

        Livewire::actingAs($user)->test(Chat::class)
            ->set('photo', $photo)
            ->call('sendMessage');

        Http::assertSent(function ($request): bool {
            $messages = $request['messages'];
            $lastMessage = end($messages);

            return is_array($lastMessage['content'])
                && $lastMessage['content'][0]['type'] === 'image'
                && $lastMessage['content'][0]['source']['type'] === 'base64';
        });
    }

    public function test_requires_either_message_or_photo(): void
    {
        $user = User::factory()->create();

        Livewire::actingAs($user)->test(Chat::class)
            ->set('message', '')
            ->call('sendMessage')
            ->assertHasErrors('message');

        $this->assertDatabaseCount('chat_messages', 0);
    }

    public function test_rejects_non_image_files(): void
    {
        $user = User::factory()->create();

        $file = UploadedFile::fake()->create('document.pdf', 100, 'application/pdf');

        Livewire::actingAs($user)->test(Chat::class)
            ->set('photo', $file)
            ->assertHasErrors('photo');
    }

    public function test_rejects_photo_larger_than_10_mb_with_friendly_message(): void
    {
        $user = User::factory()->create();

        $file = UploadedFile::fake()->image('big.jpg')->size(11000);

        Livewire::actingAs($user)->test(Chat::class)
            ->set('photo', $file)
            ->assertHasErrors(['photo' => ReceiptImageException::TOO_LARGE_MESSAGE]);
    }

    public function test_accepts_photo_up_to_10_mb(): void
    {
        $user = User::factory()->create();

        $file = UploadedFile::fake()->image('besar.jpg')->size(9000);

        Livewire::actingAs($user)->test(Chat::class)
            ->set('photo', $file)
            ->assertHasNoErrors('photo');
    }

    public function test_rejects_unsupported_format_with_friendly_message(): void
    {
        $user = User::factory()->create();

        $file = UploadedFile::fake()->create('IMG_0001.heic', 500, 'image/heic');

        Livewire::actingAs($user)->test(Chat::class)
            ->set('photo', $file)
            ->assertHasErrors(['photo' => ReceiptImageException::UNSUPPORTED_FORMAT_MESSAGE]);
    }

    public function test_gif_is_rejected_with_format_message(): void
    {
        $user = User::factory()->create();

        $file = UploadedFile::fake()->image('animasi.gif');

        Livewire::actingAs($user)->test(Chat::class)
            ->set('photo', $file)
            ->assertHasErrors(['photo' => ReceiptImageException::UNSUPPORTED_FORMAT_MESSAGE]);
    }

    public function test_failed_temporary_upload_shows_friendly_message(): void
    {
        $user = User::factory()->create();

        Livewire::actingAs($user)->test(Chat::class)
            ->call('_uploadErrored', 'photo', null, false)
            ->assertHasErrors(['photo' => ReceiptImageException::TOO_LARGE_MESSAGE]);
    }

    public function test_large_photo_is_shrunk_below_the_limit_before_sending_to_claude(): void
    {
        $user = User::factory()->create();
        $this->fakeClaudeText('Baik.');

        $path = $this->noisyPng(1600, 1200);
        $this->assertGreaterThan(ReceiptImagePreparer::MAX_BYTES, filesize($path));

        Livewire::actingAs($user)->test(Chat::class)
            ->set('photo', UploadedFile::fake()->createWithContent('struk.png', file_get_contents($path)))
            ->call('sendMessage')
            ->assertHasNoErrors();

        Http::assertSent(function ($request): bool {
            $messages = $request['messages'];
            $source = end($messages)['content'][0]['source'];
            $bytes = base64_decode($source['data']);
            [$width, $height] = getimagesizefromstring($bytes);

            return $source['media_type'] === 'image/jpeg'
                && strlen($bytes) <= ReceiptImagePreparer::MAX_BYTES
                && max($width, $height) <= ReceiptImagePreparer::MAX_DIMENSION;
        });
    }

    public function test_small_photo_is_sent_unchanged_with_its_real_media_type(): void
    {
        $user = User::factory()->create();
        $this->fakeClaudeText('Baik.');

        $photo = UploadedFile::fake()->image('struk.png', 300, 200);
        $original = file_get_contents($photo->getRealPath());

        Livewire::actingAs($user)->test(Chat::class)
            ->set('photo', $photo)
            ->call('sendMessage');

        Http::assertSent(function ($request) use ($original): bool {
            $messages = $request['messages'];
            $source = end($messages)['content'][0]['source'];

            return $source['media_type'] === 'image/png' && $source['data'] === base64_encode($original);
        });
    }

    public function test_photo_with_spoofed_extension_is_rejected_before_calling_claude(): void
    {
        $user = User::factory()->create();
        $this->fakeClaudeText('Baik.');

        // Isi file GIF tapi dinamai .jpg: lolos validasi nama, ditolak saat dicek isinya.
        $gif = UploadedFile::fake()->image('animasi.gif');
        $path = sys_get_temp_dir().'/'.uniqid('spoof_').'.jpg';
        copy($gif->getRealPath(), $path);
        $photo = new UploadedFile($path, 'struk.jpg', 'image/jpeg', null, true);

        // Panggil ChatAssistant langsung supaya pemeriksaan isi file di server yang diuji.
        try {
            app(ChatAssistant::class)->handle($user, 'catat ini', $photo);
            $this->fail('ReceiptImageException seharusnya dilempar.');
        } catch (ReceiptImageException $exception) {
            $this->assertSame('unsupported_format', $exception->reason);
            $this->assertSame(ReceiptImageException::UNSUPPORTED_FORMAT_MESSAGE, $exception->userMessage());
        }

        Http::assertNothingSent();
        $this->assertDatabaseCount('chat_messages', 0);
    }

    public function test_rejected_photo_shows_error_keeps_text_and_uses_no_quota(): void
    {
        Log::spy();
        $user = User::factory()->create();
        $this->fakeClaudeText('Baik.');

        $this->mock(ReceiptImagePreparer::class)
            ->shouldReceive('prepare')
            ->andThrow(ReceiptImageException::tooLarge('image/jpeg', 9_000_000));

        Livewire::actingAs($user)->test(Chat::class)
            ->set('message', 'catat struk ini')
            ->set('photo', UploadedFile::fake()->image('struk.jpg'))
            ->call('sendMessage')
            ->assertHasErrors(['photo' => ReceiptImageException::TOO_LARGE_MESSAGE])
            ->assertSet('message', 'catat struk ini');

        Http::assertNothingSent();
        $this->assertDatabaseCount('chat_messages', 0);

        Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $message, array $context): bool => $context['reason'] === 'too_large'
                && $context['bytes'] === 9_000_000
                && ! array_key_exists('data', $context));
    }

    /**
     * PNG berisi noise acak: sulit dikompres, jadi ukurannya pasti melewati batas 4 MB.
     */
    private function noisyPng(int $width, int $height): string
    {
        $image = imagecreatetruecolor($width, $height);

        for ($y = 0; $y < $height; $y++) {
            for ($x = 0; $x < $width; $x++) {
                imagesetpixel($image, $x, $y, random_int(0, 0xFFFFFF));
            }
        }

        $path = sys_get_temp_dir().'/'.uniqid('noisy_').'.png';
        imagepng($image, $path, 0);

        return $path;
    }

    public function test_function_call_from_photo_is_still_logged(): void
    {
        $user = User::factory()->create();
        $category = Category::factory()->create(['user_id' => $user->id, 'type' => TransactionType::Pengeluaran]);

        $this->fakeClaudeToolUse('tambah_transaksi', [
            'items' => [['type' => 'pengeluaran', 'category_id' => $category->id, 'amount' => 20000, 'transaction_date' => '2026-11-02']],
        ]);

        $photo = UploadedFile::fake()->image('struk.jpg');

        Livewire::actingAs($user)->test(Chat::class)
            ->set('photo', $photo)
            ->call('sendMessage');

        $this->assertSame(AiFunctionStatus::Success, AiFunctionLog::where('user_id', $user->id)->first()->status);
    }
}
