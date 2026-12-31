<?php

namespace App\Console\Commands;

use App\Channels\EbayEnvironment;
use App\Channels\EbayOAuth;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Throwable;

final class ConnectEbay extends Command
{
    protected $signature = 'ebay:connect
        {--check-app : Validate only the App ID and Cert ID without seller consent}
        {--publish : Request inventory write access during seller consent}
        {--dispatch : Request fulfilment write access for live dispatch}';

    protected $description = 'Check eBay credentials or obtain a private seller refresh token without enabling sync';

    public function handle(): int
    {
        if (! EbayEnvironment::allows('ebay-uk') || ($this->option('dispatch') && EbayEnvironment::sandbox())) {
            $this->error('Check the eBay target and application environment. Dispatch requires production.');

            return self::FAILURE;
        }
        $target = config('marketplaces.ebay_environment');
        $this->line("eBay UK ($target)");
        $settings = config('marketplaces.ebay-uk');
        if (blank($settings['client_id'] ?? null) || blank($settings['client_secret'] ?? null)) {
            $this->error('Set EBAY_UK_CLIENT_ID (App ID) and EBAY_UK_CLIENT_SECRET (Cert ID).');

            return self::FAILURE;
        }
        try {
            if ($this->option('check-app')) {
                $response = EbayOAuth::token($settings, ['grant_type' => 'client_credentials', 'scope' => EbayOAuth::SCOPE]);
                if ($response->ok() && is_string($response->json('access_token')) && filled($response->json('access_token'))) {
                    $this->info('Application credentials accepted. Seller access is checked separately.');

                    return self::SUCCESS;
                }
                $this->error('eBay rejected the application credentials. Check the keyset and target.');

                return self::FAILURE;
            }
            if (! $this->input->isInteractive() || blank(config('marketplaces.ebay_runame'))) {
                $this->error('Set EBAY_UK_REDIRECT_URI to the OAuth RuName and run interactively.');

                return self::FAILURE;
            }
            $file = app()->environmentPath()."/.env.ebay-$target-token.local";
            if (file_exists($file) || is_link($file)) {
                $this->error('Move the previous private token file before requesting another grant.');

                return self::FAILURE;
            }
            $state = Str::random(48);
            $this->line('Open this URL and approve access as the intended UK seller.');
            $this->line(EbayOAuth::consentUrl($state, $this->option('publish'), $this->option('dispatch')));
            $redirect = $this->secret('Paste the full HTTPS address after consent', false);
            $refresh = EbayOAuth::exchange((string) $redirect, $state);

            // Never print a grant, overwrite an existing file or mutate a running site's environment.
            $mask = umask(0077);
            try {
                $handle = fopen($file, 'xb');
            } finally {
                umask($mask);
            }
            $line = "EBAY_UK_REFRESH_TOKEN='$refresh'\n";
            try {
                if (fwrite($handle, $line) !== strlen($line) || ! fflush($handle)) {
                    $this->error('Could not save the complete token. Discard the incomplete file.');

                    return self::FAILURE;
                }
            } finally {
                fclose($handle);
            }
            $this->info('Copy the line from '.basename($file).' to your private '.$target.' settings, then remove the token file.');

            return self::SUCCESS;
        } catch (Throwable) {
            // Transport exceptions can include credentials, codes or seller details.
            $this->error('eBay setup failed. Check the keyset, RuName, consent response and private file permissions.');

            return self::FAILURE;
        }
    }
}
