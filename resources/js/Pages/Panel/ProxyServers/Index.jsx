import SecretInput from '@/Components/SecretInput';
import PanelLayout from '@/Layouts/PanelLayout';
import { router, useForm, usePage } from '@inertiajs/react';
import { useState } from 'react';

const ROLE_LABELS = {
    pool: 'Пул',
    spare: 'Запасний',
    drain: 'Звільняється',
};

const ROLE_COLORS = {
    pool: '#16a34a',
    spare: '#2563eb',
    drain: '#ca8a04',
};

function emptyCreate() {
    return {
        host: '',
        port: 22,
        username: 'root',
        password: '',
        label: '',
        role: 'pool',
        is_active: true,
    };
}

function roleBadge(role, acceptsNewOffers) {
    const key = ROLE_LABELS[role] ? role : 'pool';

    return (
        <>
            <span style={{ color: ROLE_COLORS[key], fontWeight: 600 }}>{ROLE_LABELS[key]}</span>
            {key === 'pool' && !acceptsNewOffers && (
                <div className="field-hint" style={{ color: '#ca8a04' }}>не приймає нові</div>
            )}
        </>
    );
}

function statusBadge(server) {
    const status = server.health?.status || 'unchecked';
    if (!server.is_active) {
        return <span className="badge badge-warn">Вимкнений</span>;
    }
    if (status === 'ok') {
        return <span className="badge badge-ok">OK</span>;
    }
    if (status === 'down') {
        return <span className="badge badge-error">Down</span>;
    }

    return <span className="badge">ще не перевіряли</span>;
}

export default function ProxyServersIndex({ servers = [], roles = ['pool', 'spare', 'drain'] }) {
    const { flash, errors = {} } = usePage().props;
    const [editingId, setEditingId] = useState(null);
    const [checkingId, setCheckingId] = useState(null);
    const [checkingAll, setCheckingAll] = useState(false);
    const createForm = useForm(emptyCreate());
    const editForm = useForm({
        host: '',
        port: 22,
        username: 'root',
        password: '',
        label: '',
        role: 'pool',
        is_active: true,
        has_password: false,
    });

    const activeCount = servers.filter((server) => server.is_active).length;
    const poolCount = servers.filter((server) => (server.role || 'pool') === 'pool' && server.is_active).length;
    const spareCount = servers.filter((server) => server.role === 'spare' && server.is_active).length;
    const offerSum = servers.reduce((sum, server) => sum + (server.offers_count || 0), 0);
    const editing = servers.find((server) => server.id === editingId) ?? null;

    const startEdit = (server) => {
        setEditingId(server.id);
        editForm.setData({
            host: server.host ?? '',
            port: server.port || 22,
            username: server.username || 'root',
            password: '',
            label: server.label ?? '',
            role: server.role || 'pool',
            is_active: server.is_active !== false,
            has_password: Boolean(server.has_password),
        });
        editForm.clearErrors();
    };

    const cancelEdit = () => {
        setEditingId(null);
        editForm.reset();
        editForm.clearErrors();
    };

    const submitCreate = (e) => {
        e.preventDefault();
        createForm.post(route('proxy-servers.store'), {
            preserveScroll: true,
            onSuccess: () => createForm.reset(),
        });
    };

    const submitEdit = (e) => {
        e.preventDefault();
        if (!editingId) {
            return;
        }
        editForm.post(route('proxy-servers.update', editingId), {
            preserveScroll: true,
            onSuccess: () => setEditingId(null),
        });
    };

    const checkServer = (server) => {
        setCheckingId(server.id);
        router.post(route('proxy-servers.check', server.id), {}, {
            preserveScroll: true,
            onFinish: () => setCheckingId(null),
        });
    };

    const checkAll = () => {
        setCheckingAll(true);
        router.post(route('proxy-servers.check-all'), {}, {
            preserveScroll: true,
            onFinish: () => setCheckingAll(false),
        });
    };

    const toggleActive = (server) => {
        router.post(route('proxy-servers.update', server.id), {
            host: server.host,
            port: server.port,
            username: server.username,
            label: server.label,
            role: server.role || 'pool',
            is_active: !server.is_active,
        }, { preserveScroll: true });
    };

    const removeServer = (server) => {
        if (!window.confirm(`Прибрати проксі ${server.host}? Офери на ньому лишаться, поки їх не перекинеш на CF.`)) {
            return;
        }
        if (editingId === server.id) {
            setEditingId(null);
        }
        router.delete(route('proxy-servers.destroy', server.id), { preserveScroll: true });
    };

    const createError = createForm.errors.host || createForm.errors.password || errors?.host;
    const editError = editForm.errors.host || editForm.errors.password;

    return (
        <PanelLayout title="Проксі" wide>
            <header className="page-header cf-pool-header">
                <div>
                    <h2>Проксі-сервери</h2>
                    <p>
                        Край замість помаранчевої хмари: сіра CF-зона як DNS, HTTPS (Let’s Encrypt) тут,
                        HTTP на origin. З таблиці оферів → <strong>Проксі</strong>.
                    </p>
                </div>
                {servers.length > 0 && (
                    <p className="cf-pool-summary">
                        <strong>{poolCount}</strong> у пулі
                        {spareCount > 0 && (
                            <>
                                <span>·</span>
                                {spareCount} запасн{spareCount === 1 ? 'ий' : 'их'}
                            </>
                        )}
                        <span>·</span>
                        {activeCount} активних
                        <span>·</span>
                        {offerSum} оферів
                    </p>
                )}
            </header>

            {flash?.warning && (
                <div className="card" style={{ marginBottom: '1rem', borderColor: '#fbbf24' }}>
                    <p className="card-desc" style={{ color: '#fbbf24', margin: 0 }}>{flash.warning}</p>
                </div>
            )}

            <section className="card">
                <h3>Додати проксі</h3>
                <p className="card-desc">
                    VPS після bootstrap-edge-proxy.sh. SSH тільки з панелі, не з ноутбука.
                    Запасний стоїть прогрітий: нові офери на нього не сідають, а якщо робочий впаде —
                    евакуація переїде сюди відразу. Без запасного — розкидає між робочими як завжди.
                </p>
                <form className="cf-pool-form" onSubmit={submitCreate} autoComplete="off">
                    <div className="field">
                        <label htmlFor="proxy-label">Назва</label>
                        <input
                            id="proxy-label"
                            type="text"
                            value={createForm.data.label}
                            onChange={(e) => createForm.setData('label', e.target.value)}
                            placeholder="Edge 1"
                            autoComplete="off"
                        />
                    </div>
                    <div className="field">
                        <label htmlFor="proxy-host">IP</label>
                        <input
                            id="proxy-host"
                            type="text"
                            value={createForm.data.host}
                            onChange={(e) => createForm.setData('host', e.target.value)}
                            placeholder="95.170.13.113"
                            required
                            spellCheck={false}
                            autoComplete="off"
                        />
                    </div>
                    <div className="field">
                        <label htmlFor="proxy-port">Порт</label>
                        <input
                            id="proxy-port"
                            type="number"
                            value={createForm.data.port}
                            onChange={(e) => createForm.setData('port', Number(e.target.value))}
                        />
                    </div>
                    <div className="field">
                        <label htmlFor="proxy-user">SSH user</label>
                        <input
                            id="proxy-user"
                            type="text"
                            value={createForm.data.username}
                            onChange={(e) => createForm.setData('username', e.target.value)}
                            autoComplete="off"
                        />
                    </div>
                    <div className="field">
                        <label htmlFor="proxy-pass">SSH пароль</label>
                        <SecretInput
                            id="proxy-pass"
                            value={createForm.data.password}
                            onChange={(e) => createForm.setData('password', e.target.value)}
                            autoComplete="new-password"
                        />
                    </div>
                    <div className="field">
                        <label htmlFor="proxy-role">Роль</label>
                        <select
                            id="proxy-role"
                            value={createForm.data.role}
                            onChange={(e) => createForm.setData('role', e.target.value)}
                        >
                            {roles.map((r) => (
                                <option key={r} value={r}>{ROLE_LABELS[r] || r}</option>
                            ))}
                        </select>
                    </div>
                    <div className="cf-pool-form__actions">
                        {createError && (
                            <p className="field-hint" style={{ color: '#f87171' }}>{createError}</p>
                        )}
                        <button type="submit" className="btn btn-primary" disabled={createForm.processing}>
                            {createForm.processing ? 'Додаю…' : 'Додати'}
                        </button>
                    </div>
                </form>
            </section>

            <div className="table-wrap cf-pool-table">
                <div className="btn-row" style={{ marginBottom: '0.75rem' }}>
                    <button
                        type="button"
                        className="btn btn-ghost btn-sm"
                        disabled={checkingAll || servers.length === 0}
                        onClick={checkAll}
                    >
                        {checkingAll ? 'Перевіряю…' : 'Перевірити всі'}
                    </button>
                </div>
                <table>
                    <thead>
                        <tr>
                            <th>Назва</th>
                            <th>IP</th>
                            <th>Роль</th>
                            <th>Оферів</th>
                            <th>Статус</th>
                            <th>Перевірка</th>
                            <th />
                        </tr>
                    </thead>
                    <tbody>
                        {servers.length === 0 ? (
                            <tr>
                                <td colSpan={7} className="field-hint">Поки порожньо — додай VPS після bootstrap.</td>
                            </tr>
                        ) : servers.map((server) => (
                            <tr
                                key={server.id}
                                className={[
                                    server.is_active ? undefined : 'is-muted',
                                    editingId === server.id ? 'is-editing' : undefined,
                                ].filter(Boolean).join(' ') || undefined}
                            >
                                <td>
                                    <strong>{server.display_label}</strong>
                                    {server.health?.message && (
                                        <div className="field-hint">{server.health.message}</div>
                                    )}
                                </td>
                                <td><code>{server.host}:{server.port || 22}</code></td>
                                <td>{roleBadge(server.role, server.accepts_new_offers)}</td>
                                <td className="col-num">{server.offers_count}</td>
                                <td>{statusBadge(server)}</td>
                                <td>
                                    {server.health?.checked_at
                                        ? <span className="cf-pool-check__time">{server.health.checked_at}</span>
                                        : <span className="cf-pool-check__empty">—</span>}
                                </td>
                                <td>
                                    <div className="offer-actions">
                                        <button
                                            type="button"
                                            className="btn btn-ghost btn-sm"
                                            disabled={checkingId === server.id}
                                            onClick={() => checkServer(server)}
                                        >
                                            {checkingId === server.id ? '…' : 'Перевірити'}
                                        </button>
                                        <button
                                            type="button"
                                            className="btn btn-ghost btn-sm"
                                            onClick={() => toggleActive(server)}
                                        >
                                            {server.is_active ? 'Вимкнути' : 'Увімкнути'}
                                        </button>
                                        <button
                                            type="button"
                                            className="btn btn-ghost btn-sm"
                                            onClick={() => startEdit(server)}
                                        >
                                            Змінити
                                        </button>
                                        <button
                                            type="button"
                                            className="btn btn-ghost btn-sm"
                                            onClick={() => removeServer(server)}
                                        >
                                            Видалити
                                        </button>
                                    </div>
                                </td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>

            {editing && (
                <section className="card" style={{ marginTop: '1rem' }}>
                    <h3>Змінити {editing.display_label}</h3>
                    <form onSubmit={submitEdit} autoComplete="off">
                        <div className="field-row cf-pool-edit">
                            <div className="field">
                                <label htmlFor="proxy-edit-label">Назва</label>
                                <input
                                    id="proxy-edit-label"
                                    type="text"
                                    value={editForm.data.label}
                                    onChange={(e) => editForm.setData('label', e.target.value)}
                                    placeholder="Edge 1"
                                    autoComplete="off"
                                />
                            </div>
                            <div className="field">
                                <label htmlFor="proxy-edit-host">IP</label>
                                <input
                                    id="proxy-edit-host"
                                    type="text"
                                    value={editForm.data.host}
                                    onChange={(e) => editForm.setData('host', e.target.value)}
                                    required
                                    spellCheck={false}
                                    autoComplete="off"
                                />
                            </div>
                            <div className="field">
                                <label htmlFor="proxy-edit-port">Порт</label>
                                <input
                                    id="proxy-edit-port"
                                    type="number"
                                    value={editForm.data.port}
                                    onChange={(e) => editForm.setData('port', Number(e.target.value))}
                                />
                            </div>
                            <div className="field">
                                <label htmlFor="proxy-edit-user">SSH user</label>
                                <input
                                    id="proxy-edit-user"
                                    type="text"
                                    value={editForm.data.username}
                                    onChange={(e) => editForm.setData('username', e.target.value)}
                                    autoComplete="off"
                                />
                            </div>
                            <div className="field">
                                <label htmlFor="proxy-edit-pass">SSH пароль</label>
                                <SecretInput
                                    id="proxy-edit-pass"
                                    value={editForm.data.password}
                                    onChange={(e) => editForm.setData('password', e.target.value)}
                                    placeholder={editForm.data.has_password ? 'залишити поточний' : 'пароль'}
                                    autoComplete="new-password"
                                />
                            </div>
                            <div className="field">
                                <label htmlFor="proxy-edit-role">Роль</label>
                                <select
                                    id="proxy-edit-role"
                                    value={editForm.data.role}
                                    onChange={(e) => editForm.setData('role', e.target.value)}
                                >
                                    {roles.map((r) => (
                                        <option key={r} value={r}>{ROLE_LABELS[r] || r}</option>
                                    ))}
                                </select>
                            </div>
                        </div>
                        {editError && (
                            <p className="field-hint" style={{ color: '#f87171' }}>{editError}</p>
                        )}
                        <div className="btn-row">
                            <button type="submit" className="btn btn-primary" disabled={editForm.processing}>
                                {editForm.processing ? 'Зберігаю…' : 'Зберегти'}
                            </button>
                            <button type="button" className="btn btn-ghost" onClick={cancelEdit}>
                                Скасувати
                            </button>
                        </div>
                    </form>
                </section>
            )}
        </PanelLayout>
    );
}
