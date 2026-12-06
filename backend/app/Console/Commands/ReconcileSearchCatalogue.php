<?php

namespace App\Console\Commands;

use App\Models\BlogPost;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\SiteSetting;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

class ReconcileSearchCatalogue extends Command
{
    protected $signature = 'catalogue:reconcile-search {--apply : Save reviewed changes}';

    protected $description = 'Preview or apply reviewed catalogue identities and public search settings';

    public function handle(): int
    {
        $manifest = File::json(resource_path('data/search-catalogue-2026-12.json'), JSON_THROW_ON_ERROR);
        $apply = (bool) $this->option('apply');
        $changed = 0;
        $conflicts = 0;

        DB::transaction(function () use ($manifest, $apply, &$changed, &$conflicts) {
            $pending = [];
            foreach (['products' => Product::class, 'categories' => ProductCategory::class, 'articles' => BlogPost::class] as $group => $model) {
                foreach ($manifest[$group] as $entry) {
                    $record = $model::whereKey($entry['id'])->where('slug', $entry['slug'])->lockForUpdate()->first();
                    if (! $record) {
                        continue;
                    }
                    if (! $this->stage($record, $entry)) {
                        $this->warn("Review required: {$group} {$entry['id']} has newer source data.");
                        $conflicts++;

                        continue;
                    }
                    if ($record->isDirty()) {
                        $this->line("{$group} {$entry['id']}: ".implode(', ', array_keys($record->getDirty())));
                        $pending[] = $record;
                        $changed++;
                    }
                }
            }

            if ($apply && $conflicts) {
                $this->warn('The catalogue changed since review. No updates were saved.');
                $changed = 0;

                return;
            }
            if ($apply) {
                foreach ($pending as $record) {
                    if ($record instanceof BlogPost) {
                        $record->timestamps = false;
                    }
                    $record->save();
                }
            }

            $knownValues = [
                'home_welding_service_slug' => ['Custom Metal Fabrication & Welding Services', 'custom-fabrication'],
                'blog_hero_title' => ['Blog edit', 'Commercial kitchen fabrication guides'],
                'site_name' => ['Midia M Metal', 'Midia Metal'],
            ];
            foreach ($knownValues as $key => [$old, $new]) {
                $query = SiteSetting::where('key', $key)->where('value', $old);
                if ($query->exists()) {
                    $this->line("Setting: {$key}");
                    if ($apply) {
                        $query->update(['value' => $new]);
                    }
                    $changed++;
                }
            }

            // Only public editorial settings. Keep legal documents and transactional records intact.
            $settings = SiteSetting::whereIn('group', ['general', 'home', 'about', 'contact', 'services', 'portfolio', 'blog', 'seo'])
                ->whereIn('type', ['text', 'textarea', 'richtext'])->where('value', 'like', '%Midia M Metal%')->lockForUpdate()->get();
            foreach ($settings as $setting) {
                if (array_key_exists($setting->key, $knownValues)) {
                    continue;
                }
                $value = preg_replace('/\bMidia M Metal\b/u', 'Midia Metal', $setting->value);
                if ($value !== $setting->value) {
                    if ($apply) {
                        $setting->update(['value' => $value]);
                    }
                    $changed++;
                }
            }
            $authors = BlogPost::where('author', 'Midia M Metal');
            $changed += $authors->count();
            if ($apply) {
                // Changing a trading name must not imply that the article was rewritten.
                $authors->toBase()->update(['author' => 'Midia Metal']);
            }
        });

        $this->info(($apply ? 'Applied' : 'Preview').": {$changed} changes, {$conflicts} conflicts.");

        return $conflicts ? self::FAILURE : self::SUCCESS;
    }

    private function stage(Model $record, array $entry): bool
    {
        foreach ($entry['attributes'] ?? [] as $key => $change) {
            $current = $record->getAttribute($key);
            // The live import rewrote media hostnames in some reviewed QA descriptions.
            $review = app()->environment('qa') ? array_replace($change, $change['qa'] ?? []) : $change;
            if ($current === $review['set']) {
                continue;
            }
            if ($current !== $change['set'] && ! in_array(hash('sha256', (string) $current), [$change['was'], $review['was']], true)) {
                return false;
            }
            $record->setAttribute($key, $review['set']);
        }
        if (isset($entry['specifications'])) {
            $specs = $record->specifications ?? [];
            foreach ($entry['specifications'] as $key => $change) {
                $current = $specs[$key] ?? null;
                if ($current === $change['set']) {
                    continue;
                }
                if ($current !== $change['was']) {
                    return false;
                }
                if ($change['set'] === null) {
                    unset($specs[$key]);
                } else {
                    $specs[$key] = $change['set'];
                }
            }
            if ($specs !== ($record->specifications ?? [])) {
                $record->specifications = $specs;
            }
        }

        return true;
    }
}
