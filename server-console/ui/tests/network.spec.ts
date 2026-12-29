import { expect, test } from "@playwright/test";

test("owner can read the network slice and confirm a scoped IP rule", async ({ page }) => {
  const revision = "f".repeat(64);
  const age = Math.round(Date.now() / 1000);
  await page.route("**/api/network", (route) => route.fulfill({ json: {
    observed_at: new Date().toISOString(),
    access: { state: "open", revision, policy: { mode: "open", allow: [], deny: [] } },
    listeners: { partial: false, rows: [
      { protocol: "tcp", address: "::", interface: "", port: 443, owners: [{ name: "apache2", pid: 42 }] },
      { protocol: "tcp", address: "192.0.2.1", interface: "", port: 8443, owners: [{ name: "console", pid: 64 }] },
    ] },
    academy: { status: "ok", people: [{ name: "Тестовый сотрудник", ip: "192.0.2.2", seen: age }],
      login_events: [{ at: age, result: "failed", ip: "192.0.2.2" }] },
    https_peers: { distinct: 1, rows: [{ ip: "192.0.2.3", connections: 2 }] },
    vpn: [],
  } }));
  await page.route("**/api/network/policy", (route) => {
    expect(route.request().headers()["x-csrf-token"]).toBeTruthy();
    expect(route.request().postDataJSON()).toEqual({
      mode: "open", revision, allow: [], deny: ["192.0.2.2"], password: "browser-fixture-password", otp: "",
    });
    return route.fulfill({ json: {
      state: "active", revision: "a".repeat(64), policy: { mode: "open", allow: [], deny: ["192.0.2.2/32"] },
    } });
  });
  await page.goto("/#server");
  await page.getByLabel("Логин", { exact: true }).fill("owner");
  await page.getByLabel("Пароль", { exact: true }).fill("browser-fixture-password");
  await page.getByRole("button", { name: "Войти", exact: true }).click();
  const network = page.getByRole("region", { name: "Сеть и доступ" });
  await expect(network.getByText("apache2 (42)")).toBeVisible();
  await expect(network.locator('td[data-label="Процесс и PID"]').first()).toBeVisible();
  await network.getByLabel("Фильтр портов").fill("8443");
  await expect(network.getByText("apache2 (42)")).toHaveCount(0);
  await network.getByRole("button", { name: "Активность Академии" }).click();
  await expect(network.getByText("Тестовый сотрудник")).toBeVisible();
  await expect(network.getByText("Ошибка входа", { exact: true })).toBeVisible();
  await network.getByText("TCP-соединения на порту 443").click();
  await expect(network.getByText("192.0.2.3", { exact: true })).toBeVisible();
  await network.getByRole("button", { name: "IP-защита" }).click();
  await network.getByLabel("Заблокированные IP и CIDR").fill("192.0.2.2");
  await network.getByRole("button", { name: "Применить правила" }).click();
  const confirm = page.getByRole("dialog");
  await confirm.getByLabel("Пароль владельца").fill("browser-fixture-password");
  await confirm.getByRole("button", { name: "Подтвердить" }).click();
  await expect(network.getByLabel("Заблокированные IP и CIDR")).toHaveValue("192.0.2.2/32");
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
});
