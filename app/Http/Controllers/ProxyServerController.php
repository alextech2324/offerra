<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreProxyServerRequest;
use App\Http\Requests\UpdateProxyServerRequest;
use App\Models\ProxyServer;
use App\Services\ProxyHealthMonitor;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

class ProxyServerController extends Controller
{
    public function index(): Response
    {
        $servers = ProxyServer::query()
            ->orderBy('id')
            ->get()
            ->map(fn (ProxyServer $server) => $server->toPanelArray())
            ->values();

        return Inertia::render('Panel/ProxyServers/Index', [
            'servers' => $servers,
            'roles' => ProxyServer::ROLES,
        ]);
    }

    public function store(StoreProxyServerRequest $request): RedirectResponse
    {
        $data = $request->validated();
        $host = trim((string) $data['host']);

        ProxyServer::query()->create([
            'host' => $host,
            'port' => (int) ($data['port'] ?? 22),
            'username' => $data['username'] ?? 'root',
            'password' => filled($data['password'] ?? null) ? $data['password'] : null,
            'label' => $data['label'] ?? null,
            'is_active' => $request->boolean('is_active', true),
            'role' => ProxyServer::normalizeRole($data['role'] ?? null),
        ]);

        return redirect()
            ->route('proxy-servers.index')
            ->with('success', "Проксі {$host} додано.");
    }

    public function update(UpdateProxyServerRequest $request, ProxyServer $proxyServer): RedirectResponse
    {
        $data = $request->validated();
        $proxyServer->host = trim((string) $data['host']);
        $proxyServer->port = (int) ($data['port'] ?? 22);
        $proxyServer->username = $data['username'] ?? 'root';
        $proxyServer->label = $data['label'] ?? null;
        $proxyServer->role = ProxyServer::normalizeRole($data['role'] ?? $proxyServer->role);
        if ($request->has('is_active')) {
            $proxyServer->is_active = $request->boolean('is_active');
        }
        if (filled($data['password'] ?? null)) {
            $proxyServer->password = $data['password'];
        }
        $proxyServer->save();

        return redirect()
            ->route('proxy-servers.index')
            ->with('success', 'Проксі оновлено.');
    }

    public function destroy(ProxyServer $proxyServer): RedirectResponse
    {
        $label = $proxyServer->displayLabel();
        $proxyServer->delete();

        return redirect()
            ->route('proxy-servers.index')
            ->with('success', "{$label} видалено. Офери на ньому лишаються, поки їх не перекинеш назад на CF.");
    }

    public function check(ProxyServer $proxyServer, ProxyHealthMonitor $monitor): RedirectResponse
    {
        $result = $monitor->check($proxyServer);

        return redirect()
            ->route('proxy-servers.index')
            ->with(
                ($result['ok'] ?? false) ? 'success' : 'warning',
                $proxyServer->displayLabel().': '.($result['message'] ?? 'немає відповіді'),
            );
    }

    public function checkAll(ProxyHealthMonitor $monitor): RedirectResponse
    {
        $ok = 0;
        $fail = 0;
        foreach (ProxyServer::query()->orderBy('id')->get() as $server) {
            $result = $monitor->check($server);
            if ($result['ok'] ?? false) {
                $ok++;
            } else {
                $fail++;
            }
        }

        return redirect()
            ->route('proxy-servers.index')
            ->with(
                $fail === 0 ? 'success' : 'warning',
                $fail === 0
                    ? "Усі проксі OK ({$ok})."
                    : "Перевірка: {$ok} OK, {$fail} down.",
            );
    }
}
