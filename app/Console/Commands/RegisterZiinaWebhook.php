<?php

namespace App\Console\Commands;

use App\Models\ZiinaAccount;
use App\Services\Ziina\ZiinaClient;
use Illuminate\Console\Command;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Str;

class RegisterZiinaWebhook extends Command
{
    protected $signature = 'ziina:register-webhook
        {account? : ZiinaAccount id (defaults to the only account when there is one)}
        {--url= : This site\'s public https address, for example https://your-domain}
        {--force : Do not ask to confirm}';

    protected $description = 'Register the Ziina webhook for an account and store its signing secret';

    public function handle(): int
    {
        $base = rtrim((string) $this->option('url'), '/');

        if (! str_starts_with($base, 'https://')) {
            $this->error('The --url option is required and must be an https address that Ziina can reach.');

            return self::FAILURE;
        }

        $account = $this->resolveAccount();

        if ($account === null) {
            return self::FAILURE;
        }

        $url = $base.route('webhook.ziina', $account->id, false);

        if (! $this->option('force')
            && ! $this->confirm("A Ziina account has only one webhook address. This replaces it with {$url}. Continue?")) {
            $this->line('Nothing changed.');

            return self::FAILURE;
        }

        $secret = Str::random(64);

        try {
            $accepted = app()->make(ZiinaClient::class, ['apiKey' => $account->api_key])->registerWebhook($url, $secret);
        } catch (RequestException $e) {
            $this->error('Ziina refused the request (HTTP '.$e->response->status().'). Nothing was saved.');

            return self::FAILURE;
        } catch (ConnectionException) {
            $this->error('Could not reach Ziina. Nothing was saved.');

            return self::FAILURE;
        }

        if (! $accepted) {
            $this->error('Ziina did not accept the webhook. Nothing was saved.');

            return self::FAILURE;
        }

        // webhook_secret is not mass-assignable (encrypted cast), so set it directly.
        $account->webhook_secret = $secret;
        $account->save();

        $this->info("Webhook registered for {$account->account_name} (#{$account->id}) at {$url}.");

        return self::SUCCESS;
    }

    private function resolveAccount(): ?ZiinaAccount
    {
        $id = $this->argument('account');

        if ($id !== null) {
            $account = ZiinaAccount::find($id);

            if ($account === null) {
                $this->error("No Ziina account with id {$id}.");
            }

            return $account;
        }

        if (ZiinaAccount::count() !== 1) {
            $this->error('Pass the account id, for example ziina:register-webhook 1 --url=...');

            return null;
        }

        return ZiinaAccount::first();
    }
}
