<?php

namespace Tests\Feature;

use App\Models\Club;
use App\Models\ClubType;
use App\Models\Page;
use App\Models\Post;
use App\Models\User;
use App\Support\RichTextSanitizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RichTextSanitizationTest extends TestCase
{
    use RefreshDatabase;

    private Club $club;

    private User $author;

    protected function setUp(): void
    {
        parent::setUp();

        $clubType = ClubType::create([
            'code' => 'craft_lodge',
            'name' => 'Craft Lodge',
            'available_modules' => [],
        ]);

        $this->club = Club::create([
            'club_type_id' => $clubType->id,
            'name' => 'Alpha Lodge',
            'slug' => 'alpha-lodge',
        ]);

        $this->author = User::factory()->create();
    }

    public function test_script_tags_are_stripped_from_post_content(): void
    {
        $post = Post::create([
            'club_id' => $this->club->id,
            'author_id' => $this->author->id,
            'title' => 'Hello',
            'slug' => 'hello',
            'content' => '<p>Welcome</p><script>alert("xss")</script>',
        ]);

        $this->assertStringNotContainsString('<script', $post->fresh()->content);
        $this->assertStringContainsString('Welcome', $post->fresh()->content);
    }

    public function test_inline_event_handlers_are_stripped(): void
    {
        $post = Post::create([
            'club_id' => $this->club->id,
            'author_id' => $this->author->id,
            'title' => 'Hello',
            'slug' => 'hello-2',
            'content' => '<p onclick="steal()">Click me</p>',
        ]);

        $content = $post->fresh()->content;

        $this->assertStringNotContainsString('onclick', $content);
        $this->assertStringContainsString('Click me', $content);
    }

    public function test_javascript_urls_are_stripped_from_links(): void
    {
        $post = Post::create([
            'club_id' => $this->club->id,
            'author_id' => $this->author->id,
            'title' => 'Hello',
            'slug' => 'hello-3',
            'content' => '<a href="javascript:alert(1)">tap</a>',
        ]);

        $this->assertStringNotContainsString('javascript:', $post->fresh()->content);
    }

    public function test_safe_formatting_survives(): void
    {
        $html = '<p><strong>Bold</strong> and <em>italic</em> with a <a href="https://example.com">link</a></p>';

        $post = Post::create([
            'club_id' => $this->club->id,
            'author_id' => $this->author->id,
            'title' => 'Hello',
            'slug' => 'hello-4',
            'content' => $html,
        ]);

        $content = $post->fresh()->content;

        $this->assertStringContainsString('<strong>Bold</strong>', $content);
        $this->assertStringContainsString('<em>italic</em>', $content);
        $this->assertStringContainsString('https://example.com', $content);
    }

    public function test_block_content_is_sanitized(): void
    {
        $page = Page::create([
            'club_id' => $this->club->id,
            'title' => 'Landing',
            'slug' => 'landing',
            'blocks' => [
                ['type' => 'text', 'content' => '<p>Fine</p><script>alert(1)</script>'],
                ['type' => 'text', 'content' => '<img src=x onerror="alert(1)">'],
            ],
        ]);

        $blocks = $page->fresh()->blocks;

        $this->assertStringNotContainsString('<script', $blocks[0]['content']);
        $this->assertStringContainsString('Fine', $blocks[0]['content']);
        $this->assertStringNotContainsString('onerror', $blocks[1]['content']);
    }

    public function test_a_block_saved_without_an_id_is_read_with_a_stable_one_from_its_place(): void
    {
        $page = Page::create([
            'club_id' => $this->club->id,
            'title' => 'Contact',
            'slug' => 'two-forms',
            'blocks' => [
                ['type' => 'contact_form'],
                ['id' => 'kept', 'type' => 'text', 'content' => '<p>Hi</p>'],
                ['type' => 'contact_form'],
            ],
        ]);

        $this->assertSame(['b0', 'kept', 'b2'], array_column($page->fresh()->blocks, 'id'));
        $this->assertSame(['b0', 'kept', 'b2'], array_column($page->fresh()->blocks, 'id'));
        $this->assertFalse($page->fresh()->isDirty('blocks'));
    }

    public function test_text_and_address_fields_holding_a_list_or_a_bad_address_are_emptied_not_stored(): void
    {
        $page = Page::create([
            'club_id' => $this->club->id,
            'title' => 'Landing',
            'slug' => 'landing-lists',
            'blocks' => [
                ['type' => 'text', 'content' => ['<img src=x onerror=alert(1)>']],
                ['type' => 'media_text', 'body' => ['<script>alert(1)</script>'], 'image_url' => ['javascript:alert(2)']],
                ['type' => 'youtube', 'button_url' => ['javascript:alert(3)']],
                ['type' => 'post_header', 'back_url' => 'javascript:alert(4)'],
                ['type' => 'text', 'content' => '<p>Fine</p>'],
            ],
        ]);

        $stored = json_encode($page->fresh()->blocks);

        $this->assertStringNotContainsString('onerror', $stored);
        $this->assertStringNotContainsString('alert', $stored);
        $this->assertStringContainsString('Fine', $stored);
    }

    public function test_empty_content_is_left_alone(): void
    {
        $post = Post::create([
            'club_id' => $this->club->id,
            'author_id' => $this->author->id,
            'title' => 'Hello',
            'slug' => 'hello-5',
            'content' => '',
        ]);

        $this->assertSame('', $post->fresh()->content);
    }

    public function test_sanitizer_keeps_the_editors_text_size_classes(): void
    {
        $html = RichTextSanitizer::sanitize('<p>Normal <span class="rt-size-large">big</span> text</p>');

        $this->assertStringContainsString('<span class="rt-size-large">big</span>', $html);
    }

    public function test_sanitizer_leaves_null_untouched(): void
    {
        $this->assertNull(RichTextSanitizer::sanitize(null));
    }

    public function test_forms_and_page_covering_styles_are_removed_but_looks_stay(): void
    {
        $clean = RichTextSanitizer::sanitize(
            '<form action="https://evil.example"><input name="password"><button>Sign in</button></form>'
            .'<div style="position:fixed; top:0; left:0; width:100vw; height:100vh; background:#fff">cover</div>'
            .'<p style="background:url(javascript:alert(1)); color: #123456; text-align: center">looks</p>'
            .'<span style="font-family: &quot;Playfair Display&quot;, serif; z-index: 9">font</span>'
        );

        $this->assertStringNotContainsString('<form', $clean);
        $this->assertStringNotContainsString('<input', $clean);
        $this->assertStringNotContainsString('<button', $clean);
        $this->assertStringNotContainsString('evil.example', $clean);
        $this->assertStringNotContainsString('position', $clean);
        $this->assertStringNotContainsString('z-index', $clean);
        $this->assertStringNotContainsString('url(', $clean);
        $this->assertStringContainsString('style="width: 100vw; height: 100vh; background: #fff"', $clean);
        $this->assertStringContainsString('color: #123456; text-align: center', $clean);
        $this->assertStringContainsString('Playfair Display', $clean);
        $this->assertStringContainsString('looks', $clean);
    }
}
