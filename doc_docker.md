# Using the docker image

A docker version of LibreSpeed is available here: [GitHub Packages](https://github.com/librespeed/speedtest/pkgs/container/speedtest)

# Alpine Linux variant

An Alpine Linux based docker version of LibreSpeed is also available here: [GitHub Packages](https://github.com/librespeed/speedtest/pkgs/container/speedtest) under all the tags that have the `-alpine` suffix. This variant is significantly smaller but can have slightly different behaviour due to its toolchain being based in [musl](https://en.wikipedia.org/wiki/Musl) libc as mentioned in [here](https://alpinelinux.org/about/).

## Quickstart

If you just want to try it, the fastest way is:

```shell
docker run -p 80:8080 -d --name speedtest --rm ghcr.io/librespeed/speedtest
```

Then go with your browser to port 80 of your server and try it out. If port 80 is already in use, adjust the first number in 80:8080 above.
Default is to run in standalone mode.

The image supports `standalone`, `frontend`, `backend`, and `dual` modes. It validates `MODE` and `WEBPORT` before starting Apache; `WEBPORT` must be an integer from 1 through 65535.

Container health checks follow the selected mode. Backend containers probe `/empty.php`; standalone, frontend, and dual containers probe the UI entrypoint at `/`.

## Docker Compose

In production environments we would recommend using docker-compose.

To start the container using [docker compose](https://docs.docker.com/compose/) the following `docker-compose.yml` configuration can be used:

```yml
version: '3.7'
services:
  speedtest:
    container_name: speedtest
    image: ghcr.io/librespeed/speedtest:latest
    restart: always
    environment:
      MODE: standalone
      #TITLE: "LibreSpeed"
      #TAGLINE: "No Flash, No Java, No Websockets, No Bullsh*t"
      #TELEMETRY: "false"
      #ENABLE_ID_OBFUSCATION: "false"
      #REDACT_IP_ADDRESSES: "false"
      #PASSWORD:
      #GDPR_EMAIL: "privacy@example.com"
      #HIDE_PROXY_IP: "10.0.0.1"
      #DISABLE_IPINFO: "false"
      #IPINFO_APIKEY: "your api key"
      #DISTANCE: "km"
      #WEBPORT: 8080
    ports:
      - "80:8080" # webport mapping (host:container)
```

Please adjust the environment variables according to the intended operating mode.

## Standalone mode

If you want to install LibreSpeed on a single server, you need to configure it in standalone mode. To do this, set the `MODE` environment variable to `standalone`.

The test can be accessed on port 80.

Here's a list of additional environment variables available in this mode:

* __`TITLE`__: Title of your speed test. Default value: `LibreSpeed`
* __`TAGLINE`__: Slogan shown below the heading on the modern frontend (`index-modern.html`). Default value: `No Flash, No Java, No Websockets, No Bullsh*t`
* __`USE_NEW_DESIGN`__: When set to `true`, enables the new modern frontend design. When set to `false` (default), uses the classic design. The design can also be switched using URL parameters (`?design=new` or `?design=old`). Default value: `false`
* __`SERVER_LIST_URL`__: When set, both frontend designs load their server list from this URL instead of the generated or mounted `server-list.json`. This is useful if you want the containerized frontend to consume a remote shared server list.
* __`TELEMETRY`__: Whether to enable telemetry or not. If enabled, you maybe want your data to be persisted. See below. Default value: `false`
* __`ENABLE_ID_OBFUSCATION`__: When set to true with telemetry enabled, test IDs are obfuscated, to avoid exposing the database internal sequential IDs. Default value: `false`
* __`OBFUSCATION_SALT`__: The salt string that is used to obfuscate the test IDs. The format should be a 2 byte hex string (e.g. `0x1234abcd`). If not specified, a random one will be generated.
* __`REDACT_IP_ADDRESSES`__: When set to true with telemetry enabled, IP addresses and hostnames are redacted from the collected telemetry, for better privacy. Default value: `false`
* __`DB_TYPE`__: When set to one of the supported DB-Backends it will use this instead of the default sqlite database backend. TELEMETRY has to be set to `true`. Also you have to create the database as described in [doc.md](doc.md#creating-the-database). Supported backend types are:
  * sqlite - no additional settings required
  * mysql, postgresql - set additional env-variables:
    * DB_HOSTNAME - Name or IP of the DB server
    * DB_PORT (mysql only) - Port where DB is running
    * DB_NAME - Name of the telemetry db
    * DB_USERNAME, DB_PASSWORD - credentials of the user with read and update permissions to the db
  * mssql - not supported in docker image yet (feel free to open a PR with that, has to be done in `entrypoint.sh`)
* __`PASSWORD`__: Password to access the stats page. If not set, stats page will not allow accesses.
* __`GDPR_EMAIL`__: Email address displayed in the privacy policy for data deletion requests. If not set, the default placeholder text will be shown. This should be set to comply with GDPR requirements when running in production. Must be specified when telemetry is enabled. Note: the old `EMAIL` environment variable is still accepted as a fallback but is deprecated — please migrate to `GDPR_EMAIL`.
* __`HIDE_PROXY_IP`__: A single reverse proxy IPv4 or IPv6 address to suppress from [`getIP.php`](doc.md#getipphp) responses when it is resolved as the client IP. Set this on the container serving the endpoint. Unset by default.
* __`DISABLE_IPINFO`__: If set to `true`, ISP info, approximate location, and distance will not be fetched from either [ipinfo.io](https://ipinfo.io) or the offline database. Default value: `false`
* __`IPINFO_APIKEY`__: Optional API key for [ipinfo.io](https://ipinfo.io). Without a key, the unauthenticated IPinfo endpoint is used for basic ISP/location metadata. The key is retained for full API and distance support.
* __`DISTANCE`__: When `DISABLE_IPINFO` is set to false, this specifies how the distance from the server is measured. Can be either `km` for kilometers, `mi` for miles, or an empty string to disable distance measurement. Default value: `km`
* __`IPINFO_ASN_DB`__: Optional path to an offline ASN MMDB. Default: `backend/country_asn.mmdb`.
* __`IPINFO_COUNTRY_DB`__: Optional path to an offline country MMDB. Default: the configured ASN database.
* __`IPINFO_CITY_DB`__: Optional path to a compatible IPinfo or MaxMind city MMDB for approximate city, region, country, and coordinates.
* __`IP_PROVIDER_REGISTRY_FILE`__: Optional explicit path to a provider registry. The path must be readable JSON with a `providers` array. If an explicitly configured path is missing, unreadable, malformed, or lacks that array, all external providers are disabled rather than falling back to bundled or built-in providers. With no explicit setting, the runtime uses the deployment root, backend copy, or built-in fallback in that order.
Provider positive, negative, and cooldown caches are invalidated when effective provider settings, offline database paths/file state, or the relevant API-key hash changes. Distance lookup contacts IPinfo only when the effective registry enables its `ipinfo` provider and uses the registry timeout; a cached server coordinate can still be reused, otherwise distance is omitted. If a reliable POSIX effective UID is unavailable, cache path construction and cache reads/writes are disabled.
For a customized `ipinfo` client `url_template`, set an approved HTTPS `server_location_url` if uncached distance coordinates are required; otherwise distance is omitted without an HTTP request. The configured provider token is appended to that server endpoint. The canonical `https://ipinfo.io/{ip}/json` template retains the legacy IPinfo server-location endpoint.
* __`TRUSTED_PROXIES`__: Optional comma-separated proxy IP/CIDR networks (for example `10.0.0.0/8,192.168.0.0/16`); `TRUSTED_PROXY_IPS` is an accepted alias. `X-Forwarded-For` is parsed from right to left. When neither setting is set, immediate private, loopback, link-local, or CGNAT peers retain legacy X-Forwarded-For compatibility, while public or otherwise untrusted direct peers use `REMOTE_ADDR`. `Client-IP`, `X-Real-IP`, and `CF-Connecting-IPv6` require an explicit matching trusted-proxy entry. Proxies must overwrite or remove client-supplied copies of forwarding headers.
* __`WEBPORT`__: Allows choosing a custom port for the included web server. Must be an integer from 1 through 65535. Default value: `8080`. Note that you will have to expose it through docker with the -p argument. This is not the port where the service is exposed outside docker!

If telemetry is enabled, a stats page will be available at `http://your.server/results/stats.php`, but a password must be specified.

### Persist sqlite database

Default DB driver is sqlite. The DB file is written to `/database/db.sql`.

So if you want your data to be persisted over image updates, you have to mount a volume with `-v $PWD/db-dir:/database`.

#### Example Standalone Mode with telemetry

This command starts LibreSpeed in standalone mode, with persisted telemetry, ID obfuscation and a stats password, on port 86:

```shell
docker run -e MODE=standalone -e TELEMETRY=true -e ENABLE_ID_OBFUSCATION=true -e PASSWORD="yourPasswordHere" -e WEBPORT=86 -p 86:86 -v $PWD/db-dir/:/database -it ghcr.io/librespeed/speedtest
```

## Multiple Points of Test

For multiple servers, you need to set up 1+ LibreSpeed backends, and 1 LibreSpeed frontend.

### Backend mode

In backend mode, LibreSpeed provides only a test point with no UI. To do this, set the `MODE` environment variable to `backend`.

The following backend files can be accessed on port 80: `garbage.php`, `empty.php`, `getIP.php`

The backend web root contains the backend files and supporting data/provider files, but no frontend index pages, JavaScript, images, or other UI assets. The container health check probes `/empty.php`, which is a backend endpoint that returns HTTP 200.

Here's a list of additional environment variables available in this mode:

* __`HIDE_PROXY_IP`__: See [Standalone mode](#standalone-mode).
* __`IPINFO_APIKEY`__: Optional API key for [ipinfo.io](https://ipinfo.io). If no API key is provided, the unauthenticated IPinfo endpoint is attempted first and the offline MMDB is used as fallback.

#### Example Backend mode

This command starts LibreSpeed in backend mode, with the default settings, on port 80:

```shell
docker run -e MODE=backend -p 80:8080 -it ghcr.io/librespeed/speedtest
```

### Frontend mode

In frontend mode, LibreSpeed serves clients the Web UI and a list of servers. To do this:

* Set the `MODE` environment variable to `frontend`
* Create a servers.json file with your test points. The syntax is the following:

    ```jsonc
    [
        {
            "name": "Friendly name for Server 1",
            "server" :"//server1.mydomain.com/",
            "dlURL" :"garbage.php",
            "ulURL" :"empty.php",
            "pingURL" :"empty.php",
            "getIpURL" :"getIP.php"
        },
        {
            "name": "Friendly name for Server 2",
            "server" :"https://server2.mydomain.com/",
            "dlURL" :"garbage.php",
            "ulURL" :"empty.php",
            "pingURL" :"empty.php",
            "getIpURL" :"getIP.php"
        },
        //...more servers...
    ]
    ```

    Note: if a server only supports HTTP or HTTPS, specify the protocol in the server field. If it supports both, just use `//`.
* Mount this file to `/servers.json` in the container (example at the end of this file)

The test can be accessed on port 80.

The frontend, standalone, and dual modes retain the full UI web root, including the design switcher, static assets, and configuration files. Their container health checks probe the UI entrypoint at `/`.

The list of environment variables available in this mode is the same as [above in standalone mode](#standalone-mode).

If you want the Docker frontend to load its server list from another URL instead of `/servers.json`, set `SERVER_LIST_URL`:

```shell
docker run -e MODE=frontend -e SERVER_LIST_URL="https://example.com/custom-server-list.json" -p 80:8080 -it ghcr.io/librespeed/speedtest
```

#### Example Frontend mode

This command starts LibreSpeed in frontend mode, with a given `servers.json` file, and with telemetry, ID obfuscation, and a stats password and a persistant sqlite database for results:

```shell
docker run -e MODE=frontend -e TELEMETRY=true -e ENABLE_ID_OBFUSCATION=true -e PASSWORD="yourPasswordHere" -v $PWD/servers.json:/servers.json -v $PWD/db-dir/:/database -p 80:8080 -it ghcr.io/librespeed/speedtest
```

### Dual mode

In dual mode, LibreSpeed operates as a standalone server that can also connect to other test points.
To do this:

* Set the `MODE` environment variable to `dual`
* Follow the `servers.json` instructions for the frontend mode
* The first server entry should be the local server, using the server endpoint address that a client can access.
