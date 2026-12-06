# Production

## ext-phasync and ext-swerve

Swerve runs on two PHP extensions: [ext-phasync](https://github.com/phasync/ext-phasync) 2.1 or later (the
event loop) and [ext-swerve](https://github.com/phasync/ext-swerve) 0.1 or later (request lifecycles:
`sapi()`, `run_next()`, the memo and the stat cache). `vendor/bin/swerve` on a PHP without them runs
`vendor/bin/pie install phasync/ext-phasync` and `vendor/bin/pie install phasync/ext-swerve` in the
project ([charm/composer-pie](https://github.com/charm-php/composer-pie): pre-built binaries when there
are any, else a build, with a prompt before it downloads a compiler), and starts over through
`vendor/bin/php`, which loads the project's extensions. In a Docker build or CI, run the two
commands as a build step (`COMPOSER_PIE_TOOLCHAIN=1` allows the compiler download); the Dockerfile
`vendor/bin/swerve init` writes (next release) does so, after installing `unzip`, which PIE needs to unpack the
binaries on the official images. To have them
system-wide, `pie install phasync/ext-phasync phasync/ext-swerve` as root instead. An extension that
is loaded but too old makes swerve say so and exit with code 1.

What ext-phasync does:

- A worker waits on its sockets with epoll, and is not limited by `stream_select()`, which fails for
  file descriptors of 1024 and up.
- Code that is not written for phasync cooperates: inside a coroutine, sockets and TLS, MySQL through
  mysqli or PDO, `curl_exec()` and Guzzle, pipes, file and DNS functions, `sleep()` and `usleep()` let other
  requests run instead of blocking the worker. CPU-bound code still blocks. See
  [the rule](how-it-runs.md#the-rule-never-block-a-worker).


## PHP settings swerve overrides

swerve is a long-running process, like Node.js. `php.ini` still loads the extensions and sets
everything else, but swerve overrides the settings made for shared hosting and its opcache
configuration, with one restart at startup. An explicit `-d` on the command line still wins.

| Setting | Value | Why |
|---|---|---|
| `memory_limit` | a quarter of the memory (the container's, if lower), at most 4 GiB | per worker, as V8 sizes a Node.js heap: a worker that reaches it dies and another starts |
| `max_execution_time`, `max_input_time` | 0, -1 | no per-request time limits in a long-running process |
| `open_basedir`, `disable_functions`, `disable_classes` | empty | shared-hosting fences; swerve itself needs `pcntl_*` and `posix_*` |
| `auto_prepend_file`, `auto_append_file`, `opcache.preload` | empty | no code injected into the server from outside the application |
| `realpath_cache_size`, `realpath_cache_ttl` | 64M, 86400 | files only change through a reload, which starts new workers |
| `opcache.enable_cli` | 1 | the opcode cache is off by default on the command line |
| `opcache.jit`, `opcache.jit_buffer_size` | 1054, 64M | the JIT is off by default since PHP 8.4. 1054 is the tracing JIT without register allocation: with it, PHP 8.5's tracing JIT can leave a variable undefined after an exception thrown by an internal call, such as `Fiber::resume()`, is caught in the same function |
| `opcache.memory_consumption`, `opcache.interned_strings_buffer`, `opcache.max_accelerated_files` | 4096, 64, 100000 | room for any application: the cache is reserved address space, and only takes RAM as compiled code fills it |
| `opcache.max_file_size` | 0 | every file is cached, whatever its size |
| `opcache.validate_timestamps`, `opcache.file_update_protection` | 0, 0 | changed code arrives through a reload, which makes opcache forget every script |
| `opcache.enable_file_override` | 1 | `file_exists()` and `is_file()` on PHP scripts answer from the cache |
| `opcache.save_comments` | 1 | attributes and annotations need doc comments |
| `opcache.file_cache`, `opcache.file_cache_consistency_checks`, `opcache.consistency_checks`, `opcache.protect_memory` | off | shared memory only; no debugging checks |
| `apc.enable_cli`, `apc.shm_size` | 1, 256M | the shared cache and publish/subscribe live in APCu; the size is address space, taking memory only as it fills |

## Sizing

**Workers.** One per CPU (hardware thread) it may use by default: fewer when its CPU affinity
(`taskset`, `docker --cpuset-cpus`) or its cgroup's CPU quota (`docker --cpus`, Kubernetes CPU
limits; cgroup v2 `cpu.max` or v1 CFS quota, rounded up) allows fewer. (That is from the next
release; 0.3.0 counts the machine's CPUs, so in a container pass `--workers` yourself.) On large machines fewer can be faster:
measure with your own application. In a `swerve.php` that loops, each worker holds its own copy of
your application in memory.

**Connections.** A process, the master or a worker, holds at most its open-file limit less 64
connections (`ulimit -n`; `LimitNOFILE` under systemd). At the limit, the master closes the oldest
connection still waiting for its request before it accepts another, and a worker closes one
waiting on its client (answered and lingering, reading a request head, kept alive, and last
waiting for a request body) before it takes another; each logs a warning at most once a minute.
Upgraded (101) connections and requests being handled are never closed to make room. Past a few
hundred **busy** connections per worker, waiting on them gets expensive; more workers help.

**Memory.** A worker that reaches its `memory_limit` dies with PHP's fatal error and is
replaced, losing its requests in flight; there is no recycling before that, as in Node.js.

`memory_limit` bounds the sum of the requests running at once in a worker, and a fatal error (out of
memory, say) ends the worker and every request in it, not only the request that caused it. Count
`memory_limit` as the peak of one request times the concurrency you expect.


## Behind a proxy

Behind nginx or HAProxy, `REMOTE_ADDR` is the proxy, as on php-fpm. The application reads the
`X-Forwarded-For`, `-Proto` and `-Host` headers of the proxies it trusts itself (Laravel's and
Symfony's trusted proxies, for example).

## systemd

```ini
# /etc/systemd/system/myapp.service
[Unit]
Description=myapp
After=network.target

[Service]
User=myapp
WorkingDirectory=/srv/myapp/current
ExecStart=/usr/bin/php vendor/bin/swerve --http=127.0.0.1:8080
ExecReload=/bin/kill -HUP $MAINPID
Restart=always
LimitNOFILE=1048576
# Longer than --grace (10 s), so swerve's own drain finishes first
TimeoutStopSec=20

[Install]
WantedBy=multi-user.target
```

`systemctl reload myapp` replaces each worker with one running the current code: deploy, then
reload. The old worker stops once its replacement is ready, after finishing its requests; no
connection is refused, and the cache is kept. A change to `php.ini` or to swerve itself needs a
restart. Logs go to the journal (`journalctl -u myapp`).

## Docker

```dockerfile
FROM php:8.4-cli

# Swerve needs pcntl and sockets (posix is built in); unzip lets Composer and PIE unpack archives
RUN apt-get update && apt-get install -y --no-install-recommends unzip \
    && rm -rf /var/lib/apt/lists/* \
    && docker-php-ext-install pcntl sockets
# APCu is optional (Swerve::cache(), container limits, publish/subscribe); for php:8.6-cli see Getting started
RUN pecl install apcu && docker-php-ext-enable apcu

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
WORKDIR /app

COPY composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --no-progress --no-autoloader
# The extensions into the image, so a container does not download them as it starts
RUN vendor/bin/pie install phasync/ext-phasync && vendor/bin/pie install phasync/ext-swerve

COPY . .
RUN composer dump-autoload --no-dev --optimize

EXPOSE 8080
CMD ["vendor/bin/swerve", "--http=0.0.0.0:8080"]
```

with a `.dockerignore` that keeps your own `vendor/` out of the image (the image has its own):

```text
vendor/
.git/
```

This is the Dockerfile `vendor/bin/swerve init` writes from the next release, and it builds with
either builder, the legacy one or BuildKit. Behind a busy IP address GitHub's API can refuse the
anonymous download ("Could not authenticate against github.com"). From composer-pie 0.1.2,
composer-pie then downloads the binaries from the release's public URL, checked against its
SHA256SUMS. With 0.1.1, give the build a GitHub token as a BuildKit build secret, which stays out
of the image (this needs `docker buildx`): replace the `RUN vendor/bin/pie install ...` line with

```dockerfile
RUN --mount=type=secret,id=github_token \
    if [ -s /run/secrets/github_token ]; then \
        export COMPOSER_AUTH="{\"github-oauth\":{\"github.com\":\"$(cat /run/secrets/github_token)\"}}"; \
    fi \
    && vendor/bin/pie install phasync/ext-phasync && vendor/bin/pie install phasync/ext-swerve
```

and build with `GITHUB_TOKEN=<token> docker build --secret id=github_token,env=GITHUB_TOKEN -t my-app .`.

`docker stop` sends `SIGTERM` and waits 10 s by default, as long as swerve's `--grace`: give it
`--time=20` (or `stop_grace_period: 20s` in compose), so swerve's own drain finishes first. With
0.3.0 the default `--workers` is the host's CPU count (56 on a large host), not the container's:
pass `--workers` (e.g. `CMD ["vendor/bin/swerve", "--http=0.0.0.0:8080", "--workers=4"]`). From the
next release the default follows the container's CPU limit (`docker --cpus`).

## nginx in front: TLS, and SSE through it

Swerve serves plain HTTP. For HTTPS, put a reverse proxy in front. For nginx:

```nginx
map $http_upgrade $connection_upgrade {
    default upgrade;
    ''      close;
}

server {
    listen 443 ssl;
    http2 on;
    server_name chat.example.com;
    ssl_certificate     /etc/letsencrypt/live/chat.example.com/fullchain.pem;
    ssl_certificate_key /etc/letsencrypt/live/chat.example.com/privkey.pem;

    location / {
        proxy_pass http://127.0.0.1:8080;
        proxy_http_version 1.1;
        proxy_set_header Host $host;
        proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto $scheme;
        # Upgrades (101)
        proxy_set_header Upgrade $http_upgrade;
        proxy_set_header Connection $connection_upgrade;
        # Server-Sent Events: send each event on at once, and keep long-lived requests open
        proxy_buffering off;
        proxy_read_timeout 1h;
    }
}
```

Caddy does all of that with `reverse_proxy 127.0.0.1:8080`. `REMOTE_ADDR` is then the proxy's;
the client's address is in `X-Forwarded-For` (see [Behind a proxy](#behind-a-proxy)).

## Reloads, shutdown, and long-lived connections

- On a reload or shutdown, each worker stops accepting and finishes its requests in flight; then
  every coroutine still running (upgraded connections, event streams, work in the background)
  gets a `Swerve\WorkerStoppingException` at its wait, and a second to end: a `Swerve\WebSocket`
  closes with 1001 (1012 on a reload). What still runs after `--grace` (10 s) is killed. Clients
  must reconnect, as after any server's death: `EventSource` does by itself; write reconnecting
  into other clients.

## Logs

Swerve logs to standard error, which systemd and Docker collect: notices and up. `--log=<file>`
appends to a file instead; rotate it with logrotate's `copytruncate`. PHP's own errors go to the
same place.

Next: [Troubleshooting](troubleshooting.md).
