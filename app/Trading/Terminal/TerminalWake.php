<?php

namespace App\Trading\Terminal;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Throwable;

class TerminalWake
{
    /** A hint after commit, never an execution or a retry. Terminal heartbeats recover a lost hint. */
    public function notifyPending(int $userId): bool
    {
        $url = config('terminal.gateway_wake_url');
        $token = config('terminal.gateway_wake_token');
        if (! is_string($url) || ! is_string($token) || preg_match('/^[A-Za-z0-9_-]{32,256}$/D', $token) !== 1) {
            return false;
        }
        $parts = parse_url($url);
        if (! is_array($parts) || empty($parts['host']) || ($parts['path'] ?? '') !== '/internal/wake'
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
            || (($parts['scheme'] ?? '') !== 'https' && ! (($parts['scheme'] ?? '') === 'http' && in_array($parts['host'], ['127.0.0.1', 'localhost', '[::1]'], true)))) {
            return false;
        }
        $links = collect();
        foreach (['terminal_commands', 'terminal_netting_commands'] as $table) {
            $links = $links->concat(DB::table($table.' as command')->join('terminal_links as link', 'link.id', '=', 'command.terminal_link_id')
                ->where('command.user_id', $userId)->where('link.user_id', $userId)->where('command.status', 'queued')
                ->distinct()->limit(100)->pluck('command.terminal_link_id'));
        }
        $links = $links->unique()->take(100)->map(fn ($id): int => (int) $id)->values()->all();
        if ($links === []) {
            return false;
        }
        try {
            return Http::acceptJson()->asJson()->withToken($token)->connectTimeout(0.25)->timeout(0.25)->withoutRedirecting()
                ->post($url, ['scope' => hash_hmac('sha256', 'terminal-owner:'.$userId, (string) config('app.key')), 'links' => $links])->status() === 204;
        } catch (Throwable) {
            return false;
        }
    }
}
