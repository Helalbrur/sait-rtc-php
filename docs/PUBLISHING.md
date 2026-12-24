# Working on this package

| Path | What it is |
|---|---|
| `src/Rtc.php`, `Signer.php`, `Config.php` | Used by the website: tokens, messages to the server, settings |
| `src/Server/` | The realtime server. `Connection.php` speaks the Socket.IO protocol |
| `src/Laravel/`, `config/` | Laravel shortcuts |
| `client/` | Builds `dist/` from the npm package `sait-rtc` |
| `dist/` | The browser code. It must be in git, because Composer installs from git |
| `tests/` | Security tests. They need Node.js 18 or newer |

## Try and test

```bash
composer install
npm install
php bin/sait-rtc init demo/rtc.php
php bin/sait-rtc start demo/rtc.php
```

In a second terminal: `php -S localhost:8080 -t demo`, then open http://localhost:8080.

`npm test` runs the tests. For another version: `PHP=php7.4 npm test`.

After a new version of `sait-rtc` on npm: `npm update sait-rtc && npm run build`, and commit `dist/`.
Copy changes of the server rules by hand: `calls.js`, `chat.js` and `limits.js` have a PHP file with the same job.

## First release

1. Make an empty public repository `sait-rtc-php` on GitHub and push this folder.
2. Make the first version:
   ```bash
   git tag v0.1.0
   git push origin main --tags
   ```
3. Log in on https://packagist.org with GitHub, choose **Submit** and give the address of the repository.

## Next releases

Packagist sees new tags by itself. There is no publish command:

```bash
npm test
git tag v0.1.1
git push origin main --tags
```
