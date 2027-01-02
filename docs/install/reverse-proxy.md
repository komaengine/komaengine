# A proxy or CDN in front of your site

A reverse proxy is a server that visitors reach first, and that passes each
visit on to KomaEngine: Nginx, Caddy, Traefik, or Apache in front of the Docker
container, a load balancer, or a CDN such as Cloudflare that carries your whole
site.

KomaEngine then sees every visit come from the proxy. Name the proxy in
`TRUSTED_PROXIES`, and KomaEngine believes what it says about two things: who the
visitor is, and whether they came over HTTPS.

## Do you need this?

Yes, if one of these is true:

- **The pages have no styles and the buttons do nothing**, on a site that opens over
  `https://`. The proxy handles HTTPS and KomaEngine does not know it, so it links its
  files with `http://`, and browsers refuse them.
- **One visitor's mistakes stop another.** After several wrong passwords for an
  account, nobody can sign in to it for a minute, from anywhere. All visitors count as
  one address.
- **Koma Ads counts too few views** on a busy site, for the same reason.

No, if visitors reach your web server directly. That is how the Plesk, cPanel, and
Ubuntu guides set a site up. (Plesk puts its own Nginx in front of the site, and normally
tells the web server who each visitor is. **System → Health** shows whether yours does.)

A CDN that only carries your images does not need it either
([A CDN in front of media](../storage.md#a-cdn-in-front-of-media)).

## 1. Find the proxy's address

Open **System → Health** and look at **Visitor addresses**. If you reached the page
through a proxy that is not named, it shows the proxy's address.

If you cannot sign in because the page has no styles, look at the log instead. The
first column is the address. On Docker:

```bash
docker compose --env-file ../koma.docker.env logs --tail 20 app
```

On other servers it is the access log of your web server.

A CDN has many addresses and publishes them as a list of ranges. Cloudflare's are at
<https://www.cloudflare.com/ips/>.

## 2. Name it

Write addresses, or ranges such as `172.18.0.0/16`, with commas between them. List
every proxy on the way: if Cloudflare passes visits to your Nginx, and Nginx passes
them to KomaEngine, name both.

- **Docker:** in the Docker env file, then run `up -d` as usual.

  ```dotenv
  KOMA_TRUSTED_PROXIES=172.18.0.1
  ```

- **Everywhere else:** in `.env`. If you cached the configuration, run
  `php artisan config:clear`.

  ```dotenv
  TRUSTED_PROXIES=203.0.113.7
  ```

On Docker, a proxy on the same machine shows up as an address of Docker's own network,
often `172.18.0.1`. Docker can choose another one when the network is created again
(after `down`). Look at **System → Health** if the signs above come back.

## 3. Close the way around it

**Name only proxies that are yours, and make sure visitors cannot reach KomaEngine
without going through them.** Whoever can connect from a named address can claim to
be any visitor, and so get around every limit on wrong passwords.

- **Docker:** the container's port is open to everyone unless you say otherwise. With
  the proxy on the same machine, keep the port on that machine:

  ```dotenv
  KOMA_APP_PORT=127.0.0.1:8080
  ```

- **A CDN or a load balancer:** allow only its addresses in the firewall of your server.

## 4. Check what the proxy sends

KomaEngine reads two headers, and needs the site's own host name:

| Header | What it must hold |
|---|---|
| `X-Forwarded-For` | The visitor's address, added at the end of what is there already |
| `X-Forwarded-Proto` | `https` when the visitor used HTTPS. The proxy must set it, not pass on what the visitor sent |
| `Host` | The address your visitors type, such as `manga.example.com` |

Caddy and Traefik send all three without any settings. For **Nginx**:

```nginx
location / {
    proxy_pass http://127.0.0.1:8080;
    proxy_set_header Host $host;
    proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
    proxy_set_header X-Forwarded-Proto $scheme;
    client_max_body_size 520m;
}
```

For **Apache** (with the modules `proxy`, `proxy_http`, and `headers`):

```apache
ProxyPreserveHost On
RequestHeader set X-Forwarded-Proto https
ProxyPass / http://127.0.0.1:8080/
ProxyPassReverse / http://127.0.0.1:8080/
```

KomaEngine never takes its host name from `X-Forwarded-Host`, not even from a named
proxy. Many proxies pass on whatever a visitor wrote there.

Then open **System → Health** again. **Visitor addresses** should show your own address
and say that your proxy passed it on.

## What is not accepted

`*`, a range of every address (`0.0.0.0/0`), and names such as `nginx` are not used. With
the first two, each visitor could make up an address. **System → Health** and
`php artisan koma:doctor` name every entry that is not used. The others still count.

If your proxy's address changes often, as at some cloud hosts, name the range it comes
from. Load balancers usually have an address inside your own private network, such as
`10.0.0.0/8`.
