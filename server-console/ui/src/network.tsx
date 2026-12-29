import React, { useEffect, useRef, useState } from "react";
import "./network.css";

type Api = (path: string, options?: RequestInit) => Promise<any>;
type Access = {
  revision: string;
  state: string;
  policy: { mode: "open" | "restricted"; allow: string[]; deny: string[] };
};
type Draft = { revision: string; mode: Access["policy"]["mode"]; allow: string; deny: string };
type Action = "check" | "start" | "restart" | "stop";
type Confirmation = { kind: "policy"; value: Draft } | { kind: "vpn"; action: Action };
type Snapshot = {
  observed_at: string | null;
  access: Access | null;
  listeners?: { partial: boolean; rows: {
    protocol: string; address: string; interface: string; port: number;
    owners: { name: string; pid: number }[];
  }[] } | null;
  interfaces?: { name: string; state: string; addresses: string[] }[] | null;
  default_routes?: { device: string; gateway: string | null }[] | null;
  https_peers?: { distinct: number; rows: { ip: string; connections: number }[] } | null;
  vpn?: { name: string; state: string; boot: string; version: string | null; managed: boolean }[] | null;
  academy?: { status: string; people?: { name: string; ip: string | null; seen: number }[];
    login_events?: { at: number; result: "success" | "failed"; ip: string | null }[] | null;
    people_partial?: boolean; events_partial?: boolean; address_source?: string };
};

const tabs = { ports: "Порты", academy: "Активность Академии", access: "IP-защита", vpn: "Xray и VPN" };
const actions = { check: "Проверить конфигурацию", start: "Запустить", restart: "Перезапустить", stop: "Остановить" };
const policyStates: Record<string, string> = {
  active: "Правила применены", open: "Открыт для всех IP", not_applied: "Правила на входе требуют проверки",
  unavailable: "Состояние nftables недоступно",
};
const unitStates: Record<string, string> = {
  active: "Работает", inactive: "Остановлена", failed: "Ошибка", activating: "Запускается",
  deactivating: "Останавливается", enabled: "Автозапуск включён", disabled: "Автозапуск выключен",
};
const errors: Record<string, string> = {
  invalid_network_policy: "Проверьте адреса и префиксы CIDR. Для закрытого режима нужен список разрешений.",
  stale_network_policy: "Правила уже изменились. Сбросьте черновик и проверьте текущий список.",
  https_listener_shared: "Для изменения правил порт 443 должен принадлежать только Академии.",
  https_listener_shared_or_unknown: "Пульт не смог подтвердить выделенный HTTPS-порт Академии.",
  academy_backend_not_loopback: "Проверьте привязку Moodle к локальному backend 127.0.0.1:8082.",
  https_listener_not_apache: "Слушатель 443 не подтверждён как Apache Академии.",
  foreign_academy_table: "На сервере обнаружена таблица правил с тем же именем. Требуется проверка владельцем.",
  credentials_rejected: "Проверьте пароль и код подтверждения.",
};
const time = (at: number) => new Date(at * 1000).toLocaleTimeString("ru-RU", { timeZone: "Europe/Moscow" });
const entries = (text: string) => text.split(/[,\n]+/).map((part) => part.trim()).filter(Boolean);

function draftFrom(access: Access): Draft {
  return { revision: access.revision, mode: access.policy.mode, allow: access.policy.allow.join("\n"),
    deny: access.policy.deny.join("\n") };
}

function Ports({ data }: { data: Snapshot }) {
  const [query, setQuery] = useState("");
  const needle = query.trim().toLowerCase();
  const rows = data.listeners?.rows.filter((row) =>
    [row.port, row.protocol, row.address, ...row.owners.map((owner) => owner.name)].join(" ").toLowerCase().includes(needle));
  return <>
    <label className="network-search">Фильтр портов
      <input type="search" value={query} onChange={(event) => setQuery(event.target.value)} placeholder="Порт, протокол, адрес или процесс" />
    </label>
    {!data.listeners ? <p>Показания слушателей ещё не получены.</p> : (
      <div className="network-table" tabIndex={0} aria-label="Слушающие порты">
        <table>
          <thead><tr><th>Порт</th><th>Протокол</th><th>Привязка</th><th>Процесс и PID</th></tr></thead>
          <tbody>{rows?.map((row, i) => <tr key={i}>
            <td data-label="Порт"><strong>{row.port}</strong></td><td data-label="Протокол">{row.protocol.toUpperCase()}</td>
            <td data-label="Привязка">{row.address}{row.interface && `%${row.interface}`}</td>
            <td data-label="Процесс и PID">{row.owners.map((owner) => `${owner.name} (${owner.pid})`).join(", ") || "Не определён"}</td>
          </tr>)}</tbody>
        </table>
        {rows?.length === 0 && <p>Подходящих слушателей нет.</p>}
      </div>
    )}
    {data.listeners?.partial && <p>Показаны первые 250 слушателей.</p>}
    <details>
      <summary>Интерфейсы и шлюзы</summary>
      <ul>{data.interfaces?.map((net) => <li key={net.name}><b>{net.name}</b> {net.state} · {net.addresses.join(", ")}</li>)}</ul>
      {!data.interfaces && <p>Показания интерфейсов ещё не получены.</p>}
      {data.default_routes?.map((route, i) => <p key={i}>Шлюз {route.device} · {route.gateway || "через интерфейс"}</p>)}
    </details>
  </>;
}

function Academy({ data, peers }: { data: Snapshot["academy"]; peers: Snapshot["https_peers"] }) {
  const people = data?.people || [];
  const logins = data?.login_events;
  const failed = logins?.filter((row) => row.result === "failed").length;
  const grouped = new Map<string, { people: number; success: number; failed: number }>();
  const address = (ip: string) => {
    let row = grouped.get(ip);
    if (!row) {
      row = { people: 0, success: 0, failed: 0 };
      grouped.set(ip, row);
    }
    return row;
  };
  people.forEach((person) => { if (person.ip) address(person.ip).people++; });
  logins?.forEach((event) => { if (event.ip) address(event.ip)[event.result]++; });
  return <div className="network-grid">
    <section>
      <h3>Активность за 5 минут</h3>
      <p>{data?.status === "ok" ? `${people.length}${data.people_partial ? "+" : ""} сотрудников · IP в сессии Moodle`
        : "Данные Moodle о сессиях ещё не получены."}</p>
      <div className="network-table" tabIndex={0} aria-label="Сотрудники с недавней активностью">
        <table><thead><tr><th>Сотрудник</th><th>IP</th><th>Активность</th></tr></thead>
          <tbody>{people.map((person, i) => <tr key={i}><td data-label="Сотрудник">{person.name}</td>
            <td data-label="IP">{person.ip || "—"}</td><td data-label="Активность">{time(person.seen)}</td></tr>)}</tbody>
        </table>
        {data?.status === "ok" && people.length === 0 && <p>Недавних сессий нет.</p>}
      </div>
    </section>
    <section>
      <h3>Вход в Академию · 1 час</h3>
      {logins == null ? <p>Штатный журнал входов недоступен.</p> : <>
        <p>Успешных {logins.length - (failed || 0)} · Ошибок {failed}{data?.events_partial && " · последние 100 событий"}</p>
        <div className="network-table" tabIndex={0} aria-label="События входа">
          <table><thead><tr><th>Время</th><th>IP в журнале</th><th>Результат</th></tr></thead>
            <tbody>{logins.map((row, i) => <tr key={i}><td data-label="Время">{time(row.at)}</td>
              <td data-label="IP в журнале">{row.ip || "—"}</td>
              <td data-label="Результат">{row.result === "success" ? "Вход" : "Ошибка входа"}</td></tr>)}</tbody>
          </table>
        </div>
      </>}
    </section>
    {grouped.size > 0 && <details className="network-note">
      <summary>Сводка Moodle по IP</summary>
      <div className="network-table" tabIndex={0} aria-label="Адреса в сессиях и журнале Moodle">
        <table><thead><tr><th>IP</th><th>Активность</th><th>Входы</th><th>Ошибки</th></tr></thead>
          <tbody>{[...grouped].sort((a, b) => b[1].failed - a[1].failed || b[1].people - a[1].people)
            .map(([ip, row]) => <tr key={ip}><td data-label="IP">{ip}</td><td data-label="Активность">{row.people}</td>
              <td data-label="Входы">{row.success}</td><td data-label="Ошибки">{row.failed}</td></tr>)}</tbody>
        </table>
      </div>
    </details>}
    {peers && <details className="network-note">
      <summary>TCP-соединения на порту 443</summary>
      <p>Адресов в текущем срезе {peers.distinct}</p>
      <div className="network-table" tabIndex={0} aria-label="Адреса TCP-соединений с портом 443">
        <table><thead><tr><th>Адрес соединения</th><th>Соединений</th></tr></thead>
          <tbody>{peers.rows.map((row) => <tr key={row.ip}><td data-label="Адрес соединения">{row.ip}</td>
            <td data-label="Соединений">{row.connections}</td></tr>)}</tbody>
        </table>
      </div>
    </details>}
    {data?.status === "ok" && <p className="network-note">{data.address_source === "peer"
      ? "Moodle сохраняет адрес своего сетевого узла. За прокси он может быть общим для нескольких сотрудников."
      : "Moodle использует настройки адреса клиента за прокси. Сверяйте адрес с реальным источником перед блокировкой."}</p>}
  </div>;
}

export function Network({ api, csrf }: { api: Api; csrf: string }) {
  const [tab, setTab] = useState<keyof typeof tabs>("ports");
  const [data, setData] = useState<Snapshot | null>(null);
  const [error, setError] = useState("");
  const [unavailable, setUnavailable] = useState(false);
  const [message, setMessage] = useState("");
  const [draft, setDraft] = useState<Draft | null>(null);
  const [confirmation, setConfirmation] = useState<Confirmation | null>(null);
  const [password, setPassword] = useState("");
  const [otp, setOtp] = useState("");
  const [pending, setPending] = useState(false);
  const dialog = useRef<HTMLDialogElement>(null);

  useEffect(() => {
    let active = true;
    const refresh = () => {
      if (document.visibilityState === "hidden") return;
      void api("network").then((value) => { if (active) { setData(value); setUnavailable(false); } })
        .catch(() => { if (active) setUnavailable(true); });
    };
    refresh();
    const timer = setInterval(refresh, 15000);
    document.addEventListener("visibilitychange", refresh);
    return () => { active = false; clearInterval(timer); document.removeEventListener("visibilitychange", refresh); };
  }, [api]);

  useEffect(() => {
    if (confirmation) dialog.current?.showModal();
    else dialog.current?.close();
  }, [confirmation]);

  const close = () => { setConfirmation(null); setPassword(""); setOtp(""); };
  const approve = async (event: React.FormEvent) => {
    event.preventDefault();
    if (!confirmation || pending) return;
    setPending(true);
    setError("");
    try {
      if (confirmation.kind === "policy") {
        const value = confirmation.value;
        const access = await api("network/policy", { method: "POST", headers: { "X-CSRF-Token": csrf },
          signal: AbortSignal.timeout(24000),
          body: JSON.stringify({ password, otp, mode: value.mode, revision: value.revision,
            allow: value.mode === "open" ? [] : entries(value.allow), deny: entries(value.deny) }) });
        setData((previous) => previous ? { ...previous, access } : previous);
        setDraft(null);
        setMessage(policyStates[access.state] || "Политика сохранена.");
      } else {
        const result = await api("network/vpn", { method: "POST", headers: { "X-CSRF-Token": csrf },
          body: JSON.stringify({ action: confirmation.action, password, otp }) });
        setMessage(result.state === "checked" ? "Конфигурация Xray прошла проверку." : "Команда передана systemd.");
      }
      close();
    } catch (problem) {
      const code = (problem as { code?: string }).code;
      setError((code && errors[code]) || "Операция отклонена. Проверьте состояние службы и повторите.");
      setPassword("");
      setOtp("");
    } finally { setPending(false); }
  };
  const access = data?.access;
  const rules = draft || (access && draftFrom(access));
  const isStale = unavailable || !data?.observed_at || Date.now() - Date.parse(data.observed_at) > 60000;
  return <section className="panel network-panel" aria-label="Сеть и доступ">
    <div className="section-title"><h2>Сеть и доступ</h2>
      {data?.observed_at && <span>{isStale ? "Устаревший срез" : `Срез ${time(Date.parse(data.observed_at) / 1000)}`}</span>}
    </div>
    <div className="network-tabs" aria-label="Сетевые разделы">
      {Object.entries(tabs).map(([key, title]) => <button key={key} type="button" aria-pressed={tab === key}
        onClick={() => { setTab(key as keyof typeof tabs); setMessage(""); }}>{title}</button>)}
    </div>
    {error && !confirmation && <p role="alert">{error}</p>}
    {unavailable && <p role="status">Сетевой срез недоступен.</p>}
    {message && <p role="status">{message}</p>}
    {tab === "ports" && data && <Ports data={data} />}
    {tab === "academy" && <Academy data={data?.academy} peers={data?.https_peers} />}
    {tab === "access" && <>
      <h3>Доступ к HTTPS Академии</h3>
      <p>Правила действуют на TCP 443 по адресу соединения. Блокировки имеют приоритет.</p>
      <strong>{access ? policyStates[access.state] : "Правила ещё не прочитаны"}</strong>
      {rules && <form className="network-form" onSubmit={(event) => {
        event.preventDefault(); setError(""); setConfirmation({ kind: "policy", value: rules });
      }}>
        <label>Режим<select value={rules.mode} onChange={(event) => setDraft({ ...rules, mode: event.target.value as Draft["mode"] })}>
          <option value="open">Разрешить доступ с исключениями</option>
          <option value="restricted">Только разрешённые адреса</option>
        </select></label>
        {rules.mode === "restricted" && <label>Разрешённые IP и CIDR<textarea rows={3}
          value={rules.allow} onChange={(event) => setDraft({ ...rules, allow: event.target.value })} /></label>}
        <label>Заблокированные IP и CIDR<textarea rows={3} value={rules.deny}
          onChange={(event) => setDraft({ ...rules, deny: event.target.value })} /></label>
        <p>Один адрес или подсеть на строку. Панель управления доступна на порту 8443.</p>
        <div className="network-buttons">
          <button type="submit" disabled={!draft || isStale || access?.state === "unavailable"}>Применить правила</button>
          {draft && <button type="button" onClick={() => setDraft(null)}>Сбросить черновик</button>}
        </div>
      </form>}
    </>}
    {tab === "vpn" && <>
      {data?.vpn?.length ? data.vpn.map((service) => <section key={service.name} className="network-service">
        <h3>{service.managed ? "Xray · Telegram" : service.name}</h3>
        <p>{unitStates[service.state] || service.state} · {unitStates[service.boot] || service.boot}
          {service.version && ` · сборка на диске ${service.version}`}</p>
        {service.managed && <div className="network-buttons">{Object.entries(actions).map(([action, label]) => (
          <button type="button" key={action} disabled={isStale} onClick={() => {
            setError(""); setConfirmation({ kind: "vpn", action: action as Action });
          }}>{label}</button>
        ))}</div>}
      </section>) : <p>Управляемые службы Xray и VPN в срезе отсутствуют.</p>}
    </>}
    <dialog ref={dialog} onClose={close} onCancel={(event) => { if (pending) event.preventDefault(); }}>
      {confirmation && <form className="network-form" onSubmit={(event) => void approve(event)}>
        <h3>{confirmation.kind === "policy" ? "Применить IP-защиту Академии" : actions[confirmation.action] + " Xray"}</h3>
        <p>{confirmation.kind === "policy" ? `Ограничение HTTPS на порту 443 · блокировок ${entries(confirmation.value.deny).length}`
          : "Действие применяется к исходящей службе Xray для Telegram."}</p>
        <label>Пароль владельца<input type="password" autoComplete="current-password" value={password}
          onChange={(event) => setPassword(event.target.value)} required /></label>
        <label>Одноразовый код, если настроен<input inputMode="numeric" autoComplete="one-time-code" maxLength={6}
          pattern="[0-9]{6}" value={otp} onChange={(event) => setOtp(event.target.value)} /></label>
        {error && <p role="alert">{error}</p>}
        <div className="network-buttons"><button type="submit" disabled={pending}>Подтвердить</button>
          <button type="button" disabled={pending} onClick={close}>Отмена</button></div>
      </form>}
    </dialog>
  </section>;
}
