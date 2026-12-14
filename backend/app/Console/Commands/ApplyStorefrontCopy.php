<?php

namespace App\Console\Commands;

use App\Models\BlogPost;
use App\Models\Faq;
use App\Models\PortfolioProject;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\Service;
use App\Models\SiteSetting;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use RuntimeException;

class ApplyStorefrontCopy extends Command
{
    protected $signature = 'catalogue:storefront-copy
        {--apply= : Fingerprint from the preview on this database}
        {--product-id=* : Map a reviewed product to a different local ID (source:target). Its URL must still match}';

    protected $description = 'Preview the reviewed public copy, or apply the exact preview in a single transaction';

    private const COLLECTIONS = [
        'products' => [Product::class, ['name', 'description', 'specifications', 'tags', 'show_variant_in_title']],
        'categories' => [ProductCategory::class, ['name', 'description', 'meta_description']],
        'services' => [Service::class, ['title', 'excerpt', 'features']],
        'projects' => [PortfolioProject::class, ['title', 'description']],
        'articles' => [BlogPost::class, ['excerpt', 'image_alt']],
    ];

    public function handle(): int
    {
        $copy = File::json(database_path('content/storefront-copy.json'), JSON_THROW_ON_ERROR);
        $metadata = File::json(database_path('content/product-search-metadata.json'), JSON_THROW_ON_ERROR);

        try {
            foreach ($this->option('product-id') as $mapping) {
                if (! preg_match('/^([1-9][0-9]*):([1-9][0-9]*)$/D', $mapping, $ids)
                    || ! isset($copy['products'][$ids[1]]) || isset($copy['products'][$ids[2]])) {
                    throw new RuntimeException('Check the product ID mapping. Each target must be unique.');
                }
                $copy['products'][$ids[2]] = $copy['products'][$ids[1]];
                unset($copy['products'][$ids[1]]);
            }

            return DB::transaction(function () use ($copy, $metadata) {
                $pending = [];
                foreach (self::COLLECTIONS as $group => [$class, $allowed]) {
                    $records = $class::whereKey(array_keys($copy[$group]))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
                    foreach ($copy[$group] as $id => $entry) {
                        $record = $records->get($id);
                        if (! $record || $record->slug !== $entry['slug']) {
                            throw new RuntimeException("Check the ID and URL for {$group} {$id}.");
                        }
                        $record->fill(array_intersect_key($entry['fields'], array_flip($allowed)));
                        if ($record instanceof Product) {
                            $this->productMetadata($record, $metadata[$record->slug]);
                        } elseif ($record instanceof BlogPost) {
                            $this->article($record, $entry);
                        }
                        $pending[] = $record;
                    }
                }
                $pending = array_filter([...$pending, ...$this->pages($copy)], fn (Model $record) => $record->isDirty());
                if (! $pending) {
                    $this->info('All reviewed content is already in place.');

                    return self::SUCCESS;
                }

                // Any edit between preview and application invalidates the entire write.
                $changes = [app()->environment(), DB::getDatabaseName()];
                foreach ($pending as $record) {
                    $key = $record->getTable().' '.($record instanceof SiteSetting ? $record->key : ($record->getKey() ?? 'new'));
                    $dirty = $record->getDirty();
                    $this->line($key.' → '.implode(', ', array_keys($dirty)));
                    $changes[$key] = [array_intersect_key($record->getRawOriginal(), $dirty), $dirty];
                }
                $digest = hash('sha256', json_encode($changes, JSON_THROW_ON_ERROR));
                if ($this->option('apply') === null) {
                    $this->info('Preview of '.count($pending)." records. To apply this preview use --apply={$digest}");

                    return self::SUCCESS;
                }
                if (! hash_equals($digest, (string) $this->option('apply'))) {
                    throw new RuntimeException('The preview does not match. Review the changes again.');
                }
                foreach ($pending as $record) {
                    $record->saveOrFail();
                }
                $this->info('Updated '.count($pending).' records.');

                return self::SUCCESS;
            });
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage().' No changes saved.');

            return self::FAILURE;
        }
    }

    private function productMetadata(Product $product, array $metadata): void
    {
        $product->search_title = $metadata['search_title'];
        $product->meta_description = $metadata['meta_description'];
        $captions = [];
        foreach (array_filter([$product->image, ...($product->gallery ?? [])]) as $image) {
            $key = Product::photoKey($image);
            $captions[$key] = $metadata['image_alt_texts'][$key]
                ?? throw new RuntimeException("Unreviewed image on product {$product->id}.");
        }
        // Compare the photo-to-text map, independent of MySQL's JSON key ordering.
        $stored = json_decode($product->getRawOriginal('image_alt_texts') ?? '{}', true, flags: JSON_THROW_ON_ERROR);
        if ($stored != $captions) {
            $product->image_alt_texts = $captions;
        }
    }

    private function article(BlogPost $post, array $entry): void
    {
        if (parse_url($post->image, PHP_URL_PATH) !== $entry['image']) {
            throw new RuntimeException("Check the cover photograph on article {$post->id}.");
        }
        if ($post->author === 'Midia M Metal') {
            $post->author = 'Midia Metal';
        }
        $post->content = str_replace('Midia M Metal', 'Midia Metal', $post->content);
        $paragraph = '<p>'.e($entry['addition']).'</p>';
        if (str_contains($post->content, $paragraph)) {
            return;
        }
        // Keep the surrounding article, its illustrations and all later sections intact.
        $heading = preg_quote($entry['section'], '~');
        $content = preg_replace_callback(
            "~(<h2\\b[^>]*>\\s*{$heading}\\s*</h2>.*?)(?=<h2\\b|\\z)~is",
            fn ($match) => rtrim($match[1])."\n".$paragraph."\n",
            $post->content, -1, $matches
        );
        if ($matches !== 1) {
            throw new RuntimeException("Check the section heading on article {$post->id}.");
        }
        $post->content = $content;
    }

    private function pages(array $copy): array
    {
        $pending = [];
        foreach ($copy['settings'] as $key => $value) {
            $setting = SiteSetting::where('key', $key)->lockForUpdate()->firstOrNew(
                ['key' => $key], ['group' => 'seo', 'type' => 'text']
            );
            $setting->value = $value;
            $pending[] = $setting;
        }
        foreach (SiteSetting::whereIn('key', ['contact_address', 'about_who_label'])->orderBy('id')->lockForUpdate()->get() as $setting) {
            $setting->value = str_replace(['Hainaut Business Park', 'Midia M Metal'], ['Hainault Business Park', 'Midia Metal'], $setting->value);
            $pending[] = $setting;
        }
        foreach (Faq::where('active', true)->orderBy('id')->lockForUpdate()->get() as $faq) {
            $faq->question = str_replace('Midia M Metal', 'Midia Metal', $faq->question);
            $faq->answer = str_replace('Midia M Metal', 'Midia Metal', $faq->answer);
            $pending[] = $faq;
        }
        if (! Faq::where('question', $copy['faq']['question'])->exists()) {
            $pending[] = new Faq([
                'question' => $copy['faq']['question'],
                'answer' => '<p>'.e($copy['faq']['answer']).'</p>',
                'active' => true,
                'order' => Faq::max('order') + 1,
            ]);
        }

        return $pending;
    }
}
