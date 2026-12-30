# ICTPBX Community Edition

**Developed by [ICT Innovations](https://ictinnovations.com/?utm_source=dockerhub&utm_medium=referral&utm_campaign=oss&utm_content=ictpbx)** · [All our open source projects](https://ictinnovations.com/projects/?utm_source=dockerhub&utm_medium=referral&utm_campaign=oss&utm_content=ictpbx)

A phone system and a fax server you run with one `docker run`. Desk phones and softphones register to it, callers get an IVR, calls ring groups and queues, missed calls go to voicemail, and faxes arrive by email, all managed from one web panel.

Everything is in this image: [FreeSWITCH](https://freeswitch.com) for calls and media, [ICTCore](https://github.com/ictinnovations/ictcore) for the call logic and REST API, the FusionPBX configuration schema, the Angular web panel, MariaDB and PostgreSQL. Single tenant, free, MPL 2.0. Source: [ictinnovations/ictpbx-community-edition](https://github.com/ictinnovations/ictpbx-community-edition).

## Running it

On a Linux server, use host networking so SIP and audio need no port mapping:

```bash
docker run -d --name ictpbx --network host --restart unless-stopped \
  -v ictpbx-mysql:/var/lib/mysql \
  -v ictpbx-pgsql:/var/lib/pgsql \
  -v ictpbx-etc:/usr/ictcore/etc \
  -v ictpbx-data:/usr/ictcore/data \
  -v ictpbx-fs:/var/lib/freeswitch \
  ictinnovations/ictpbx
```

The first start creates both databases and takes a minute or two. Watch it with `docker logs -f ictpbx`.

On Docker Desktop, or when the server is behind NAT, publish the ports and tell the PBX the address phones reach it at:

```bash
docker run -d --name ictpbx --restart unless-stopped \
  -e PUBLIC_HOST=203.0.113.10 -e SIP_EXT_IP=203.0.113.10 \
  -p 80:80 -p 5080:5080/udp -p 5080:5080/tcp -p 5070:5070/udp -p 5070:5070/tcp \
  -p 16384-16583:16384-16583/udp \
  -v ictpbx-mysql:/var/lib/mysql -v ictpbx-pgsql:/var/lib/pgsql \
  -v ictpbx-etc:/usr/ictcore/etc -v ictpbx-data:/usr/ictcore/data -v ictpbx-fs:/var/lib/freeswitch \
  ictinnovations/ictpbx
```

Publish SIP on the same port numbers inside and out (5080 to 5080). The PBX advertises 5080 in its SIP messages, so a remapped port breaks calls.

## First login

Open `http://<server-ip>/` and sign in as **admin@ictcore.org**. The password is generated on the first start:

```bash
docker logs ictpbx 2>&1 | grep password
```

It is also saved in the container at `/usr/ictcore/etc/initial-credentials.txt`. To pick it yourself, add `-e ADMIN_PASSWORD=...` to the first `docker run`. Change it after you log in.

## Ports

| Port | Protocol | Used for |
|---|---|---|
| 80 | TCP | Web panel, REST API, browser softphone WebSocket |
| 5080 | UDP + TCP | SIP for phones and softphones. There is no 5060 listener. |
| 5070 | UDP + TCP | SIP for trunks, only if you add one |
| 16384-16583 | UDP | Call audio (RTP) |

Open these in your firewall or cloud panel. Without the RTP range, calls connect but carry no audio.

## Settings

| Variable | Default | What it does |
|---|---|---|
| `PUBLIC_HOST` | the container's IP | Address users and phones reach the PBX at. Set it before the first start: it also names the SIP domain phones register to. |
| `ADMIN_PASSWORD` | random | Admin password, applied on the first start only |
| `SIP_EXT_IP` | auto | Public IP to advertise in SIP and SDP when behind NAT |
| `RTP_START`, `RTP_END` | 16384, 16583 | Audio port range. Publish the same range. |
| `SMTP_HOST`, `SMTP_PORT`, `SMTP_USER`, `SMTP_PASS`, `SMTP_FROM` | none | Mail server for fax to email and voicemail to email, first start only |

## Volumes

The five volumes hold everything that has to survive an upgrade: both databases, configuration with the generated passwords and keys, the PBX files the panel generates, uploads, recordings, voicemail and music on hold. To upgrade, pull and recreate with the same volumes:

```bash
docker pull ictinnovations/ictpbx
docker rm -f ictpbx
# then the same docker run as before
```

## Tags

`latest` follows the main branch. Releases are tagged by version, for example `1.2.1`, with `1.2` following the newest 1.2.x release. Images are linux/amd64.

## What it covers

- Extensions and SIP devices
- IVR menus, ring groups, follow me, time conditions and call flows
- Call queues with agents
- Voicemail, with delivery by email
- Conference rooms and music on hold
- SIP trunks, inbound DID routing and call blocking
- Live call monitoring and call detail records
- Send fax from the web panel, receive fax to email (T.38 and G.711)
- Browser softphone (needs HTTPS: put a TLS reverse proxy in front of port 80 and forward `/ws/`)

Need several customers on one system, branding or billing? That is the Service Provider Edition at [ictpbx.com](https://www.ictpbx.com).

## Useful commands

```bash
docker exec ictpbx ictpbx-fs-cli -x 'sofia status'   # FreeSWITCH console command
docker exec ictpbx supervisorctl status              # state of each service
```

---

## About ICT Innovations

[ICT Innovations](https://ictinnovations.com/?utm_source=dockerhub&utm_medium=referral&utm_campaign=oss&utm_content=ictpbx) has been building open source telephony and business software since 2005, including ICTCore, ICTFax, ICTPBX, ICTDialer, ICTHospital and ICTSchool. Installation, support and commercial editions are available for most projects. See the full list at [ictinnovations.com/projects](https://ictinnovations.com/projects/?utm_source=dockerhub&utm_medium=referral&utm_campaign=oss&utm_content=ictpbx).
