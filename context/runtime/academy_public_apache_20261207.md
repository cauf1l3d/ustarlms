# Подготовка Apache для `ustart.ru`

7 декабря 2026 года, МСК. Владелец подтвердил `Syntax OK`, работающий Apache на TCP 80 и 443, Moodle на `127.0.0.1:8082`, текущий `$CFG->wwwroot = 'https://ustar.local'` и частный Connect bridge на `127.0.0.1:18443`. Публичные резолверы вернули `A 45.129.200.98`, делегирование на `ns1.reg.ru` и `ns2.reg.ru`, пустой ответ AAAA. Соответствие A-записи WAN-адресу роутера ожидает проверки.

## Выпуск сертификата

DNS-01 позволяет выпустить публичный сертификат при текущих настройках Apache и маршрутизатора. См. [Let’s Encrypt](https://letsencrypt.org/docs/challenge-types/#dns-01-challenge).

```bash
sudo apt-get update && sudo apt-get install -y --no-install-recommends certbot dnsutils
sudo certbot certonly --manual --preferred-challenges dns --cert-name ustart.ru -d ustart.ru
```

Когда Certbot остановится на запросе DNS, в управлении зоной `ustart.ru` в Рег.ру создай TXT с полем Subdomain `_acme-challenge` и значением из терминала. В другом сеансе проверь обе авторитетные копии TXT. После совпадения нажми Enter в Certbot. См. [редактор зоны Рег.ру](https://help.reg.ru/support/dns-servery-i-nastroyka-zony/nastroyka-resursnykh-zapisey-dns/nastroyka-resursnykh-zapisey-v-lichnom-kabinete).

```bash
dig +short TXT _acme-challenge.ustart.ru @ns1.reg.ru
dig +short TXT _acme-challenge.ustart.ru @ns2.reg.ru
sudo openssl x509 -in /etc/letsencrypt/live/ustart.ru/fullchain.pem \
  -noout -subject -issuer -enddate -checkhost ustart.ru
```

Ручной DNS-01 используется для первого выпуска. В эксплуатации нужен автоматизированный DNS-01 или HTTP-01 через webroot с проверкой `certbot renew --dry-run` и перечитыванием сертификата Apache после продления. Выбор зависит от пути внешнего трафика и доступа к DNS. См. [Certbot](https://eff-certbot.readthedocs.io/en/stable/using.html#manual).

7 декабря 2026 года владелец подтвердил успешный выпуск через DNS-01. Certbot сохранил сертификат в `/etc/letsencrypt/live/ustart.ru/fullchain.pem`, срок действия до 7 марта 2027 года. Сеанс ручного выпуска завершён, автоматическое продление ещё предстоит настроить.

## Проверка конфигурации на `server1`

Скачай [ustart.ru.conf](../../scripts/infra/apache/ustart.ru.conf) в `/home/aduk`. Блок сохраняет конфигурацию среди доступных сайтов и включает её только в проверку синтаксиса.

```bash
sudo -v
sudo -n bash <<'USTAR_APACHE_CHECK'
set -eu
ustar_src=/home/aduk/ustart.ru.conf
ustar_available=/etc/apache2/sites-available/ustart.ru.conf
ustar_enabled=/etc/apache2/sites-enabled/ustart.ru.conf
if [ -e "$ustar_enabled" ] || [ -L "$ustar_enabled" ]; then
  printf '%s\n' 'ustart.ru.conf уже находится в sites-enabled.' >&2
  exit 1
fi
test ! -L "$ustar_available"
if [ -e "$ustar_available" ]; then
  cmp -- "$ustar_src" "$ustar_available"
else
  install -o root -g root -m 0644 -- "$ustar_src" "$ustar_available"
fi
apache2ctl -t -c "Include $ustar_available"
USTAR_APACHE_CHECK
```

Локальная проверка на Apache 2.4.71 прошла с тестовым сертификатом и HTTP-бэкендом. Проверены HTTPS, HTTP-редирект с параметрами, проксирование и `Location`, замена входящих заголовков IP, отказ для чужого Host и частных путей, а также запись метрик. После выпуска сертификата владелец получил `Syntax OK` на `server1` с явным `Include` подготовленного файла. Это подтверждает разбор конфига и доступность файлов сертификата для Apache. Активация сайта и проверка входа ожидаются.

## Сверка перед переключением

Команды показывают действующую A-запись, версии операторов и итог последнего запуска резервного копирования. Для выбора публичного маршрута нужен WAN IPv4 из панели роутера или сведения о внешнем входе, если он вынесен на отдельный прокси.

```bash
dig +short A ustart.ru @ns1.reg.ru
sudo sha256sum /usr/local/sbin/USTAR_ACADEMY_HTTPS_20261020.py \
  /usr/local/sbin/USTAR_HDD_BACKUP_20261006.py \
  /usr/local/sbin/USTAR_HDD_SCHEDULE_20261006.py
systemctl show --no-pager -p Id -p ActiveState -p UnitFileState \
  ustar-academy-cert-renew.timer ustar-hdd-backup.timer ustar-console-ops.service
sudo python3 -c 'import json; p="/var/lib/ustar-backup/last-hdd-scheduled-run.json"; d=json.load(open(p)); print({k:d.get(k) for k in ("phase", "success", "finished_utc")})'
```

7 декабря владелец подтвердил A-записи `ustart.ru` и `www.ustart.ru` с адресом `45.129.200.98`, выдал хеши действующих HTTPS-контроллера, HDD-оператора и планировщика. Все три совпали с исходниками. Для прямого подключения предусмотрен TCP 443 на `192.168.1.60:443`. На фото с DNS нет таблицы переадресации роутера. Сертификат и конфиг подготовлены для основного имени `ustart.ru`.

Владелец подтвердил настройку WAN и успешное завершение последнего запланированного HDD-бэкапа в `2026-12-07T00:32:33.946441+00:00` (03:32 МСК). Проверку запуска сайта начинает [временный HTTPS-пробник](../../scripts/infra/apache/ustart-lan-preflight.sh). Он сверяет хеш установленного vhost, запускает отдельный Apache на `127.0.0.1:19443`, проверяет сертификат, upstream Moodle и отказ для приватного пути. Затем он завершает свой процесс и удаляет временные файлы. На стенде подтверждены редирект Moodle, `403` для Connect bridge и закрытие временного слушателя после проверки. Основной Apache и канонический URL переключаются отдельной операцией.

Пробник на `server1` вернул `Syntax OK`, `USTART_TLS_LOGIN_HTTP=303` и `USTART_PRIVATE_BRIDGE_HTTP=403`. Офисный Windows без VPN получил `45.129.200.98` через `8.8.4.4`. Перед каноническим переключением нужен локальный ответ `192.168.1.60` на `ustart.ru` как на офисном компьютере, так и на `server1`. Публичный ответ `45.129.200.98` используется для внешнего маршрута.

## Проверка восстановления на публичном имени

[Адаптер HDD](../../scripts/infra/academy_public_backup.py) использует установленные операторы после проверки их SHA-256. При восстановлении он подключается к Apache на loopback с SNI и Host `ustart.ru`. Проверка сравнивает сертификат Apache с действующим Certbot leaf, допускает перенаправления в пределах того же HTTPS-адреса и требует страницу входа с Secure-cookie. Для самого probe DNS и WAN-маршрут не нужны.

Тесты с реальным TLS подтвердили страницу входа, сохранение пути и query при редиректе, отказ при чужом адресе, неверном сертификате и cookie без Secure. Отдельная проверка подтвердила, что планировщик получает ту же проверку восстановления. Адаптер подготовлен в репозитории. Подключение к заданиям systemd выполняется в составе переключения домена и требует приёмки на `server1`.

## Включение внутри офиса

[Оператор переключения](../../scripts/infra/academy_public_lan.py) запускается с `check`, затем с `apply`. Он требует локального DNS, успешного отчёта бэкапа и верифицирует три исторических оператора. При применении он меняет основной URL Moodle, включает отдельный TLS vhost для `ustart.ru`, передаёт новый Host приватному Connect bridge и переключает проверку восстановления в заданиях systemd. Правило допуска использует IP TCP-соединения и разрешает `192.168.1.0/24` и loopback. Набор подготовлен для LAN, а открытие доступа извне требует отдельной приёмки IP-политики. Если в пульте уже включена активная политика IP, оператор останавливается до записи файлов, поскольку текущая версия пульта рассчитана на один vhost на 443.

При ошибке входа или проверок оператора транзакция восстанавливает прежние конфиги. Для ручного отката используется действие `rollback` того же оператора. Проверены успешная транзакция, отказ при внешнем DNS и восстановление после ошибки входа. На Apache с TLS отдельно проверено, что пробный адрес за пределами разрешённой сети получает `403`. Приёмка на `server1` ожидает локальной DNS-записи.

## Условия переключения

- Сверить публичный WAN-адрес и схему доступа из офиса. При прямом пробросе публичная A-запись указывает на WAN IPv4. Локальный DNS для `ustart.ru` может возвращать `192.168.1.60` на устройствах в корпоративной сети.
- Согласовать Apache и новый канонический `$CFG->wwwroot` в одной операции с откатом. HTTPS-контроль и HDD readiness на текущем сервере привязаны к `ustar.local`. Старый инструмент проверяет число виртуальных хостов, а IP-политика пульта проверяет владельца 443. Нужна совместимая схема для этих проверок и для приватного Connect bridge. См. [предыдущее согласование topology](connect_con02_server1_20261023.md), [HTTPS-контроллер](../../scripts/infra/academy_https.py) и [HDD readiness](../../scripts/infra/hdd_backup.py).
- Перед публичным доступом проверить слушатель 443 и правило IP-доступа из двух сетей, убедиться в изоляции пульта `8443` и AutoReport `9443`. При маршрутизации через внешний proxy проверка адресов клиентов выполняется на том входе, где виден их реальный адрес.
- После смены адреса проверить вход, переписку, вложения, Connect, резервное восстановление и Web Push. Пользователи заново входят на `ustart.ru` и создают подписку на уведомления для нового сайта.
