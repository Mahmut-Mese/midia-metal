<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\Customer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ContentVideosTest extends TestCase
{
    use RefreshDatabase;

    private array $mimeFixtures = [];

    private function fileWithDetectedMime(string $name, string $contents): UploadedFile
    {
        $fixture = UploadedFile::fake()->createWithContent($name, $contents);
        $this->mimeFixtures[] = $fixture;

        // Laravel's fake file reports MIME from the filename; wrap its temporary
        // path in a real UploadedFile so validation reads the actual contents.
        return new UploadedFile($fixture->getPathname(), $name, null, null, true);
    }

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.frontend_deploy.enabled' => false]);
        Http::preventStrayRequests();
    }

    public static function contentTypes(): array
    {
        return [['services'], ['blog'], ['portfolio']];
    }

    #[DataProvider('contentTypes')]
    public function test_admin_can_create_reopen_update_and_remove_videos(string $resource): void
    {
        $this->actingAs(AdminUser::factory()->create(), 'sanctum');
        $videos = [
            ['url' => '/storage/uploads/videos/demo.mp4', 'title' => 'Installation process'],
            ['url' => 'https://youtu.be/dQw4w9WgXcQ', 'title' => null],
            ['url' => 'https://player.vimeo.com/video/123456789?h=abc123'],
        ];
        $created = $this->postJson('/api/admin/'.$resource, [
            'title' => 'Project video', 'image' => '/images/project.jpg', 'active' => true, 'videos' => $videos,
        ])->assertCreated()->assertJsonPath('videos', $videos)->json();

        $path = '/api/admin/'.$resource.'/'.$created['id'];
        $this->getJson($path)->assertOk()->assertJsonPath('videos', $videos);
        $this->getJson('/api/v1/'.$resource.'/'.$created['slug'])->assertOk()->assertJsonPath('videos', $videos);

        $this->putJson($path, ['title' => 'Renamed'])->assertOk()->assertJsonPath('videos', $videos);
        $replacement = [['url' => 'https://cdn.example.com/video.webm?signature=abc', 'title' => 'New video']];
        $this->putJson($path, ['title' => 'Renamed', 'videos' => $replacement])->assertOk()->assertJsonPath('videos', $replacement);
        $this->getJson('/api/v1/'.$resource.'/'.$created['slug'])->assertOk()->assertJsonPath('videos', $replacement);

        $this->putJson($path, ['title' => 'Renamed', 'videos' => []])->assertOk()->assertJsonPath('videos', []);
        $this->getJson($path)->assertOk()->assertJsonPath('videos', []);
        $this->getJson('/api/v1/'.$resource.'/'.$created['slug'])->assertOk()->assertJsonPath('videos', []);
    }

    #[DataProvider('contentTypes')]
    public function test_video_validation_applies_on_create_and_update(string $resource): void
    {
        $this->actingAs(AdminUser::factory()->create(), 'sanctum');
        $payload = ['title' => 'Project', 'image' => '/images/project.jpg', 'active' => true];
        $created = $this->postJson('/api/admin/'.$resource, $payload)->assertCreated()->json();
        $this->getJson('/api/v1/'.$resource.'/'.$created['slug'])->assertOk()->assertJsonPath('videos', null);

        $badVideos = [
            [['url' => 'javascript:alert(1)']],
            [['url' => 'https://www.youtube.com.evil.test/watch?v=dQw4w9WgXcQ']],
            [['url' => '//example.com/movie.mp4']],
            [['url' => 'https://vimeo.com/123', 'title' => str_repeat('x', 256)]],
            [['url' => '/video.mp4', 'html' => '<script>bad()</script>']],
            [['title' => 'Missing link']],
            array_fill(0, 21, ['url' => '/video.mp4']),
            ['named' => ['url' => '/video.mp4']],
        ];
        foreach ($badVideos as $videos) {
            $this->postJson('/api/admin/'.$resource, [...$payload, 'videos' => $videos])->assertUnprocessable();
            $this->putJson('/api/admin/'.$resource.'/'.$created['id'], [...$payload, 'videos' => $videos])->assertUnprocessable();
        }
    }

    public function test_uploads_require_admin_access(): void
    {
        $this->postJson('/api/admin/upload-video')->assertUnauthorized();
        $this->actingAs(Customer::factory()->create(), 'sanctum');
        $this->postJson('/api/admin/upload-video')->assertForbidden();
    }

    public function test_video_upload_uses_detected_mime_and_generated_filename(): void
    {
        Storage::fake('public');
        $this->actingAs(AdminUser::factory()->create(), 'sanctum');
        // A real MP4 file signature makes this exercise MIME sniffing, not a supplied MIME override.
        $file = $this->fileWithDetectedMime('misnamed.mov', pack('N', 24).'ftypisom'.pack('N', 512).'isomiso2');
        $response = $this->post('/api/admin/upload-video', ['video' => $file], ['Accept' => 'application/json'])
            ->assertCreated()->assertJsonStructure(['url', 'path', 'filename']);

        $this->assertMatchesRegularExpression('~^uploads/videos/[a-f0-9-]+\.mp4$~', $response->json('path'));
        Storage::disk('public')->assertExists($response->json('path'));
        $this->assertStringEndsWith('/storage/'.$response->json('path'), $response->json('url'));

        foreach (['webm' => 'video/webm', 'ogv' => 'video/ogg'] as $extension => $mime) {
            $response = $this->post('/api/admin/upload-video', [
                'video' => UploadedFile::fake()->create('video.'.$extension, 1024, $mime),
            ], ['Accept' => 'application/json'])->assertCreated();
            $this->assertStringEndsWith('.'.$extension, $response->json('filename'));
            Storage::disk('public')->assertExists($response->json('path'));
        }
    }

    public function test_upload_rejects_missing_oversized_and_disguised_non_video_files(): void
    {
        Storage::fake('public');
        $this->actingAs(AdminUser::factory()->create(), 'sanctum');
        $this->postJson('/api/admin/upload-video')->assertUnprocessable()->assertJsonValidationErrors('video');
        foreach ([
            $this->fileWithDetectedMime('movie.mp4', '<?php echo "not video";'),
            UploadedFile::fake()->image('photo.jpg'),
            UploadedFile::fake()->create('movie.mp4', 102401, 'video/mp4'),
            UploadedFile::fake()->create('movie.mov', 10, 'video/quicktime'),
        ] as $file) {
            $this->post('/api/admin/upload-video', ['video' => $file], ['Accept' => 'application/json'])
                ->assertUnprocessable()->assertJsonValidationErrors('video');
        }
        $this->assertSame([], Storage::disk('public')->allFiles());
    }
}
