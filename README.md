# sait/rtc

[![Latest version](https://img.shields.io/packagist/v/sait/rtc)](https://packagist.org/packages/sait/rtc)
[![Downloads](https://img.shields.io/packagist/dt/sait/rtc)](https://packagist.org/packages/sait/rtc)
![PHP 7.4 or newer](https://img.shields.io/badge/PHP-7.4%2B-777bb4)
![Laravel 7 to 13](https://img.shields.io/badge/Laravel-7%20to%2013-ff2d20)
[![License](https://img.shields.io/packagist/l/sait/rtc)](LICENSE)

Realtime **voice calls, video calls and chat** (messages, images, files) for any PHP website.
The realtime server is written in PHP, so you do not need Node.js.

| Video call | Chat |
|---|---|
| ![A video call with buttons for microphone, camera, screen sharing and recording](docs/images/video-call.png) | ![A chat between two people](docs/images/chat.png) |

- One-to-one and group calls, meetings with a code, screen sharing, recording, ringtones
- Works with plain PHP and every framework. Laravel 7 to 13 has extra shortcuts
- You decide who can log in and who may contact whom

**Start here:** [Plain PHP](#plain-php-and-other-frameworks) · [Laravel](#laravel) · [Who may contact whom](#who-may-contact-whom) ·
[Settings](#settings) · [Going live](#going-live) · [Problems](#problems)

It has two parts, like Laravel Reverb and Echo:

| Part | What it does |
|---|---|
| Realtime server | A PHP program that keeps running. Browsers stay connected to it |
| Your website | Says who the user is, and shows the calls and chat on your page |

**You need:** PHP 7.4 or newer (with curl and mbstring), Composer, and a server where a program can keep running, such as a
VPS. Most cheap shared hosting cannot do this.

## Plain PHP and other frameworks

**1. Install**

```bash
composer require sait/rtc
vendor/bin/sait-rtc init
```

This makes `rtc.php` with your settings and a secret. Do not put this file in git.

**2. Make `rtc-token.php`.** It tells the realtime server who the visitor is. Use your own login here:

```php
<?php
require 'vendor/autoload.php';
session_start();

$rtc = new Sait\Rtc\Rtc(require 'rtc.php');
$rtc->sendToken($_SESSION['user_id'] ?? null, $_SESSION['user_name'] ?? '');
```

**3. Add it to your page**

```php
<?php
require 'vendor/autoload.php';
$rtc = new Sait\Rtc\Rtc(require 'rtc.php');
?>
<div id="call"></div>
<div id="chat"></div>

<?= $rtc->scripts('/rtc-token.php') ?>
<script>
  new Realtime.VideoCall({ container: '#call' });
  new Realtime.Chat({ container: '#chat' });
</script>
```

**4. Start the realtime server**, and keep it running:

```bash
vendor/bin/sait-rtc start
```

Open your page in two different browsers, with two different users.

## Laravel

**1. Install**

```bash
composer require sait/rtc
php artisan rtc:install
```

**2. Add it to a Blade page** that needs a login:

```html
<div id="call"></div>
<div id="chat"></div>

@rtc
<script>
  new Realtime.VideoCall({ container: '#call' });
  new Realtime.Chat({ container: '#chat' });
</script>
```

**3. Start the realtime server**, and keep it running:

```bash
php artisan rtc:start
```

Laravel's logged-in user is used. The name is `$user->name`; for another one, use
`Rtc::nameUsing(fn ($user) => $user->full_name)` in `AppServiceProvider::boot()`.
If you use `config:cache`, run it again after changing `.env`.

## Who may contact whom

Normally everyone who is online can see, call and message everyone. To limit this, give the ids for each user.

```php
// Plain PHP
$rtc->sendToken($id, $name, ['12', '15']);

// Laravel, in AppServiceProvider::boot()
Rtc::contactsUsing(fn ($user) => $user->friends()->pluck('id'));
```

**Two-way (normal).** Two people can contact each other only when each is in the other's list.

**One-way.** Set `'one_way_contacts' => true`. Only the list of the person who calls or writes counts. For example,
a doctor can call a patient, but the patient cannot call the doctor or reply to a chat message.

When the list changes while someone is online:

```php
$rtc->setContacts($userId, ['12']);  // plain PHP
Rtc::refreshContacts($user);         // Laravel
```

Meeting codes work for every logged-in user, also outside their contacts.

## From your PHP code

In Laravel, write `Rtc::` instead of `$rtc->`.

| Method | What it does |
|---|---|
| `$rtc->notify($userId, $data)` | Sends your own data to one user. In the browser: `call.on('notification', (data) => ...)` |
| `$rtc->disconnect($userId)` | Ends all connections and calls of a user. **Call it when someone logs out or is blocked** |
| `$rtc->setContacts($userId, $ids)` | Changes the contacts of a user who is online. `null` means everyone |

They return `false` when the realtime server could not be reached.

## In the browser

`Realtime.VoiceCall`, `Realtime.VideoCall` and `Realtime.Chat` work like in the npm package. All options, events and
methods are in the [sait-rtc guide](https://github.com/Helalbrur/sait-rtc#readme). You do not need `url` and `auth`.

```js
const call = new Realtime.VideoCall({ container: '#call' });
call.call('12');                     // call a user by id
call.on('ended', (reason) => {});
```

With Vite, React or Vue, import the file from Composer's folder instead of using the script tags:

```js
import { setup, VideoCall } from '../../vendor/sait/rtc/dist/realtime.mjs';

setup({ url: 'http://localhost:6001', auth: '/rtc/token' });
```

Do not use the npm package `sait-rtc` with this PHP server. It connects in a way that only the Node.js server supports.

## Settings

Plain PHP: `rtc.php`. Laravel: `config/rtc.php` and `.env`.

| Setting | Normal | Meaning |
|---|---|---|
| `secret` | required | At least 32 characters. Whoever has it can log in as anyone |
| `url` | `http://localhost:6001` | The address that browsers use |
| `host`, `port` | `127.0.0.1`, `6001` | Where the server listens |
| `api_url` | this computer | The address your PHP code uses, when the realtime server is on another computer. See below |
| `features` | all | `voice`, `video`, `chat` |
| `origins` | the website in `url`, on any port | Websites that may connect, like `['https://example.com', 'https://www.example.com']`. `['*']` means all. While `url` is `localhost`, all may connect. A token is always needed |
| `one_way_contacts` | `false` | See above |
| `max_participants` | `8` | Most people in one call or meeting |
| `max_file_size` | 25 MB | In bytes |
| `ring_timeout` | `30` | Seconds |
| `rate_limit` | `true` | Limits how often one user can call, send and connect |
| `recheck_login` | `0` (off) | After this many seconds the browser must ask your website for a new token. This also ends a running call |
| `max_connections` | about 1000 | More needs the PHP extension `event`, `ev` or `uv` |
| `relay_only` | `false` | Calls only through your TURN server, so people cannot see each other's IP address |
| `stun_url`, `turn_url`, `turn_username`, `turn_credential`, `turn_secret` | | Your STUN and TURN servers |

## Going live

1. **Use HTTPS.** Browsers allow the camera and microphone only on HTTPS, or on `localhost`.
2. **Send `/realtime/` to the realtime server.** Then set `url` to your website, for example `https://example.com`.

   Nginx:
   ```nginx
   location /realtime/ {
       proxy_pass http://127.0.0.1:6001;
       proxy_http_version 1.1;
       proxy_set_header Upgrade $http_upgrade;
       proxy_set_header Connection "upgrade";
       proxy_set_header Host $host;
       proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
       proxy_read_timeout 90s;
   }
   ```

   Apache 2.4.47 or newer, after `a2enmod proxy proxy_http`:
   ```apache
   ProxyPass "/realtime/" "http://127.0.0.1:6001/realtime/" upgrade=websocket timeout=90
   ```
   Send only `/realtime/`. The server also has `/rtc-api`, which is only for your PHP code. Leave `host` at
   `127.0.0.1`, so nobody can go around the proxy.
3. **Keep it running** with Supervisor, for example in `/etc/supervisor/conf.d/rtc.conf`:
   ```ini
   [program:rtc]
   directory=/var/www/my-website
   command=php vendor/bin/sait-rtc start
   ; Laravel: command=php artisan rtc:start
   user=www-data
   autostart=true
   autorestart=true
   ```
4. **Add a TURN server** such as coturn. Without it, some calls between different networks do not connect.
   Use `turn_secret`, so every user gets a temporary password.
5. **Call `disconnect($userId)`** when someone logs out or is blocked.
6. **Restart the realtime server** after an update or a changed setting. Running calls end and browsers connect again.

**A realtime server on another computer.** Set `api_url` to its address. Messages from `notify()` are signed, but not
encrypted, so use HTTPS or a private network. With HTTPS, let its proxy also send `/rtc-api` to the realtime server, and
allow only the IP address of your website there. If you have more than one web server, keep their clocks the same (NTP).

**Content-Security-Policy.** Give your nonce to the script tags: `$rtc->scripts('/rtc-token.php', $nonce)`, or
`@rtc($nonce)` in Laravel. The policy must also allow the address in `url` in `connect-src` (also with `wss:`), and
inline styles in `style-src`.

## Problems

| Problem | Solution |
|---|---|
| `Realtime is not defined` | The realtime server is not running, or `url` is wrong |
| "Cannot reach the server" | The same, or the proxy misses the `Upgrade` lines, or the server says "refused a connection from": add that website to `origins` |
| "You could not be signed in" | The token page got no user. Or `secret` is not the same on both sides: restart the server |
| You do not see the other person | Both need a different id, and each must be in the other's contacts |
| No camera | Use HTTPS or `localhost`, and allow the camera in the browser |
| `notify()` returns `false` | The server is not running, or `api_url` is wrong |

## Limits

- One IP address can have 100 connections that are not logged in yet. Against a big attack from many addresses, use a
  firewall or a service such as Cloudflare.
- Messages and files are passed on and not saved. Use `message` events to save them yourself.
- One realtime server is one program. All users must connect to the same one.
- In a group call everyone sends to everyone, so about 4 to 6 people is comfortable.

## License

ISC. Made by Helal Uddin.
# sait-rtc-php
