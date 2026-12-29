# ICTPBX Community Edition: FreeSWITCH, FusionPBX data layer, the ICTCore
# backend, MariaDB, PostgreSQL and the Angular panel in one image.
#
# Build context is the root of ictpbx-community-edition. The backend is the
# checked-out commit itself, so it is pinned by whatever commit you build.
# Everything fetched from elsewhere is pinned to a commit SHA, because a branch
# or tag name caches on the command string and silently keeps an old checkout.
#
# This file mirrors ictcore-ce-install.sh. When the installer changes how a
# node is set up, change it here too.

# ── stage 1: the Angular panel ───────────────────────────────
# Node 16 because this is Angular 13. Node 18 and later ship OpenSSL 3, whose
# removal of md4 breaks the webpack hashing this CLI version relies on.
FROM node:16-bullseye AS gui

# ictinnovations/ictpbx-community-edition-gui. tools/mirror-ce.sh rewrites this
# line to the commit it just pushed, so the panel always matches the backend it
# was published with. Override with --build-arg to build a different revision.
ARG GUI_REF=b8b79d629c42c919f5bfa5569dd2937bdfd30b02

WORKDIR /build
RUN case "$GUI_REF" in (*[!0-9a-f]*|"") echo "GUI_REF must be a commit SHA, got '$GUI_REF'"; exit 1;; esac \
 && test "${#GUI_REF}" -eq 40 \
 && git init -q . \
 && git remote add origin https://github.com/ictinnovations/ictpbx-community-edition-gui.git \
 && git fetch -q --depth 1 origin "$GUI_REF" \
 && git checkout -q FETCH_HEAD

# --legacy-peer-deps: package.json mixes Angular 13 with packages whose peer
# ranges npm 7+ refuses to resolve on its own. The lockfile pins TypeScript to
# a 4.x that Angular 13 accepts.
RUN npm ci --legacy-peer-deps --no-audit --no-fund

# The 'community' configuration swaps in environment.community.ts, which hides
# the commercial-only menus. Same flags as ictpbx-ce-install.sh.
RUN NODE_OPTIONS='--max_old_space_size=4096' npx ng build \
      --configuration=community --aot --source-map=false --named-chunks=false \
 && test -f dist/index.html

# ── stage 2: the PBX ─────────────────────────────────────────
FROM rockylinux:8

# FusionPBX 5.5.7, the release ictcore-ce-install.sh installs. The tag is
# resolved to its commit for the same caching reason as GUI_REF.
ARG FUSIONPBX_REF=271d93396929c7ac2e84adb9097ddcc7e5c12398

LABEL org.opencontainers.image.title="ictpbx" \
      org.opencontainers.image.description="ICTPBX Community Edition: open source IP PBX with a web panel. Extensions, IVR, ring groups, call queues, voicemail, conferences and fax." \
      org.opencontainers.image.vendor="ICT Innovations" \
      org.opencontainers.image.licenses="MPL-2.0 AND MIT" \
      org.opencontainers.image.source="https://github.com/ictinnovations/ictpbx-community-edition" \
      org.opencontainers.image.url="https://ictpbx.com"

# ── repositories ─────────────────────────────────────────────
# FreeSWITCH 1.10.12 comes from Fedora Copr, the same source the ictfax image
# uses: HTTPS, GPG signed, and it builds every module ICTPBX loads. SignalWire's
# own packages need a paid token, and the okay.com.mx repo the bare-metal
# installer uses signs with a key it does not publish. beaveryoga/broadvoice
# carries libraries EL8 lacks (sofia-sip, spandsp3, libks2).
# PostgreSQL 16 comes from PGDG; Rocky 8's own module stops at 15.
RUN dnf -y install dnf-utils epel-release \
 && dnf -y config-manager --set-enabled powertools \
 && dnf -y install https://rpms.remirepo.net/enterprise/remi-release-8.rpm \
 && dnf -y install https://download.postgresql.org/pub/repos/yum/reporpms/EL-8-x86_64/pgdg-redhat-repo-latest.noarch.rpm \
 && curl -fsSL -o /etc/yum.repos.d/copr-freeswitch.repo \
      https://copr.fedorainfracloud.org/coprs/beaveryoga/FreeSWITCH-1.10.12/repo/epel-8/beaveryoga-FreeSWITCH-1.10.12-epel-8.repo \
 && curl -fsSL -o /etc/yum.repos.d/copr-freeswitch-deps.repo \
      https://copr.fedorainfracloud.org/coprs/beaveryoga/broadvoice/repo/epel-8/beaveryoga-broadvoice-epel-8.repo \
 && sed -i 's/^skip_if_unavailable=True/skip_if_unavailable=False/' /etc/yum.repos.d/copr-freeswitch*.repo \
 && dnf -y module disable postgresql \
 && dnf -y module reset php \
 && dnf -y module enable php:remi-8.3 \
 && dnf -y module enable mariadb:10.11 \
 && dnf clean all

# ── packages ─────────────────────────────────────────────────
# The FreeSWITCH modules are the ones ICTPBX's dialplan and PBX modules use:
# callcenter for call queues, voicemail, conference, lua for the call-control
# loop, curl for application.lua, xml_cdr for the PBX CDR page. mod_cdr_csv,
# mod_sndfile and mod_spandsp ship inside the main freeswitch package.
# bcg729 is left out: the Copr does not build it, and the installer already
# treats it as optional (calls fall back to PCMU/PCMA).
# libtiff-tools, ImageMagick, ghostscript and libreoffice-core are the fax and
# document toolchain; without them every document view fails.
RUN dnf -y install --setopt=install_weak_deps=False \
      httpd \
      php php-cli php-fpm php-pdo php-mysqlnd php-pgsql php-mbstring php-json \
      php-xml php-gd php-pecl-imagick php-pecl-memcached php-opcache php-process \
      mariadb-server mariadb \
      postgresql16-server postgresql16 \
      memcached \
      freeswitch freeswitch-config-vanilla freeswitch-lang-en freeswitch-lua \
      freeswitch-application-curl freeswitch-application-callcenter \
      freeswitch-application-voicemail freeswitch-application-conference \
      freeswitch-application-fifo freeswitch-application-db \
      freeswitch-application-hash freeswitch-application-expr \
      freeswitch-application-valet_parking freeswitch-application-esf \
      freeswitch-asrtts-flite freeswitch-codec-opus freeswitch-codec-passthru-g729 \
      freeswitch-xml-cdr freeswitch-format-local-stream \
      freeswitch-format-native-file freeswitch-format-tone-stream \
      libtiff-tools ImageMagick ghostscript libreoffice-core \
      cronie supervisor git curl unzip tar openssl iproute procps-ng which \
 && dnf clean all && rm -rf /var/cache/dnf

# RHEL packaging hides the MariaDB daemon in /usr/libexec and the name has
# moved between mysqld and mariadbd. Resolve it once so supervisord has a
# stable path, and fail the build if it disappears.
RUN MYSQLD=$(ls /usr/libexec/mariadbd /usr/libexec/mysqld /usr/sbin/mariadbd /usr/sbin/mysqld 2>/dev/null | head -1) \
 && test -n "$MYSQLD" \
 && ln -sf "$MYSQLD" /usr/local/bin/ictpbx-mysqld

# ── sounds ───────────────────────────────────────────────────
# The Copr builds no sound packages. Voicemail, IVR and conference prompts need
# the callie voice, and music on hold plays from music/default/<rate>, the
# layout local_stream.conf.xml expects (same as the installer seeds).
RUN set -e; S=/usr/share/freeswitch/sounds; T=$(mktemp -d); mkdir -p "$S" \
 && curl -fsSL https://files.freeswitch.org/releases/sounds/freeswitch-sounds-en-us-callie-8000-1.0.53.tar.gz \
      | tar -xz -C "$S" \
 && test -d "$S/en/us/callie/voicemail/8000" \
 && for r in 8000 16000 32000 48000; do \
      curl -fsSL "https://files.freeswitch.org/releases/sounds/freeswitch-sounds-music-$r-1.0.52.tar.gz" | tar -xz -C "$T"; \
      mkdir -p "$S/music/default/$r"; cp -f "$T/music/$r/"*.wav "$S/music/default/$r/"; \
    done \
 && rm -rf "$T" \
 && ls "$S/music/default/8000/"*.wav >/dev/null

# ── users ────────────────────────────────────────────────────
# Same arrangement as the installer: httpd and php-fpm run as ictcore,
# FreeSWITCH runs as freeswitch:daemon. ictcore joins daemon to read the files
# FreeSWITCH writes (received faxes, recordings), and freeswitch joins ictcore
# so the Lua scripts can read ictcore.conf.
RUN groupadd -f ictcore \
 && (id -u ictcore >/dev/null 2>&1 || useradd -r -g ictcore -d /usr/ictcore -M -s /sbin/nologin ictcore) \
 && (getent group daemon >/dev/null || groupadd -r daemon) \
 && (id -u freeswitch >/dev/null 2>&1 || useradd -r -g daemon -d /var/lib/freeswitch -M -s /sbin/nologin freeswitch) \
 && usermod -a -G daemon ictcore \
 && usermod -a -G ictcore freeswitch

# ── FusionPBX ────────────────────────────────────────────────
# Only its database schema and provisioning app are used; its web UI is never
# served. app.lua lives in its tree, and FreeSWITCH looks in
# /usr/share/freeswitch/scripts, so that directory becomes a symlink.
RUN mkdir -p /var/www/fusionpbx && cd /var/www/fusionpbx && git init -q . \
 && git remote add origin https://github.com/fusionpbx/fusionpbx.git \
 && git fetch -q --depth 1 origin "$FUSIONPBX_REF" \
 && git checkout -q FETCH_HEAD && rm -rf .git \
 && test -f core/upgrade/upgrade_schema.php \
 && rm -rf /usr/share/freeswitch/scripts \
 && ln -sfn /var/www/fusionpbx/app/switch/resources/scripts /usr/share/freeswitch/scripts \
 && chown -R apache:apache /var/www/fusionpbx

# ── ICTCore backend ──────────────────────────────────────────
ENV COMPOSER_ALLOW_SUPERUSER=1
RUN curl -fsSL https://getcomposer.org/installer | php -- --install-dir=/usr/local/bin --filename=composer

WORKDIR /usr/ictcore
COPY . /usr/ictcore/

# composer, then the RestServer Content-Type patch the installer re-applies
# after every composer run: getMime() must drop a "; charset=utf-8" suffix or
# JSON bodies are never decoded and every POST saves an empty row.
RUN git config --global url."https://github.com/".insteadOf "git@github.com:" \
 && composer install --no-dev --no-interaction --no-progress \
 && composer clear-cache \
 && php docker/patch-restserver.php vendor/jacwright/restserver/source/Jacwright/RestServer/RestServer.php \
 && rm -rf docker .github .dockerignore

# Directories the PBX modules write generated XML into at runtime.
RUN E=/usr/ictcore/etc/freeswitch \
 && mkdir -p $E/dialplan/ring_groups $E/dialplan/public $E/dialplan/ivr_menus \
             $E/dialplan/call_flows $E/dialplan/call_queues $E/dialplan/time_conditions \
             $E/dialplan/voicemails $E/dialplan/provider $E/dialplan/feature_codes \
             $E/directory/fpbx_extensions $E/directory/voicemails \
             $E/sip_profiles/provider $E/local_stream $E/ivr_conf \
             /usr/ictcore/log /usr/ictcore/cache /usr/ictcore/data /usr/ictcore/etc/ssh \
             /var/log/ictcore \
 && touch /usr/ictcore/log/ictcore.log \
 && chown -R ictcore:ictcore /usr/ictcore /var/log/ictcore

# ── FreeSWITCH configuration (installer step 7 and 9) ────────
COPY docker/webrtc.xml /etc/freeswitch/sip_profiles/webrtc.xml
COPY docker/opus.conf.xml /etc/freeswitch/autoload_configs/opus.conf.xml
COPY docker/cdr_csv.conf.xml /etc/freeswitch/autoload_configs/cdr_csv.conf.xml

RUN set -e; A=/etc/freeswitch/autoload_configs \
 # mod_curl (application.lua posts through it) and opus are off in vanilla.
 && sed -i 's|<!--\s*<load module="mod_curl"/>\s*-->|<load module="mod_curl"/>|' $A/modules.conf.xml \
 && (grep -q '<load module="mod_curl"/>' $A/modules.conf.xml || sed -i 's|</modules>|  <load module="mod_curl"/>\n</modules>|' $A/modules.conf.xml) \
 && (grep -q '<load module="mod_opus"/>' $A/modules.conf.xml || sed -i 's|</modules>|  <load module="mod_opus"/>\n</modules>|' $A/modules.conf.xml) \
 # Call queues need mod_callcenter; this vanilla config leaves it commented out.
 && sed -i 's|<!--\s*<load module="mod_callcenter"/>\s*-->|<load module="mod_callcenter"/>|' $A/modules.conf.xml \
 && (grep -qE '^\s*<load module="mod_callcenter"/>' $A/modules.conf.xml || sed -i 's|</modules>|  <load module="mod_callcenter"/>\n</modules>|' $A/modules.conf.xml) \
 # Comment out modules this image does not ship (verto, rtc, av, ...), which
 # would otherwise log a CRIT error on every start, then make sure the ones
 # ICTPBX needs are both installed and enabled.
 && for m in $(sed -n -E 's|^\s*<load module="(mod_[a-z0-9_]+)"/>.*|\1|p' $A/modules.conf.xml); do \
      [ -f /usr/lib64/freeswitch/mod/$m.so ] || sed -i -E "s|^(\s*)<load module=\"$m\"/>|\1<!-- <load module=\"$m\"/> not in this image -->|" $A/modules.conf.xml; \
    done \
 && for m in mod_sofia mod_lua mod_curl mod_opus mod_callcenter mod_voicemail mod_conference mod_local_stream mod_event_socket; do \
      grep -qE "^\s*<load module=\"$m\"/>" $A/modules.conf.xml || { echo "$m is not enabled" >&2; exit 1; }; \
    done \
 && sed -i 's|<!--<param name="url" value="http://127.0.0.1/app/xml_cdr/xml_cdr_import.php"/>-->|<param name="url" value="http://127.0.0.1/app/xml_cdr/xml_cdr_import.php"/>|' $A/xml_cdr.conf.xml \
 && sed -i -e 's|<!--\s*<param name="sessions-per-second"[^/]*/>\s*-->|<param name="sessions-per-second" value="100"/>|' \
           -e 's|<param name="sessions-per-second" value="[0-9]*"/>|<param name="sessions-per-second" value="100"/>|' $A/switch.conf.xml \
 # The Lua xml_handler fails on every lookup; ICTPBX serves static XML only.
 && sed -i -e 's|^\s*<param name="xml-handler-script".*|    <!-- xml-handler-script disabled: static XML only -->|' \
           -e 's|^\s*<param name="xml-handler-bindings".*|    <!-- xml-handler-bindings disabled -->|' $A/lua.conf.xml \
 && for c in conference local_stream; do [ -f $A/$c.conf.xml ] || cp $A/$c.conf $A/$c.conf.xml; done \
 && sed -i "s|</configuration>|\t<X-PRE-PROCESS cmd=\"include\" data=\"/usr/ictcore/etc/freeswitch/local_stream/*.xml\"/>\n</configuration>|" $A/local_stream.conf.xml \
 # The stock profiles collide with webrtc on 5080/5066, and the stock directory
 # (demo users 1000-1019, password 1234) shadows ICTPBX's own.
 && for p in internal external internal-ipv6 external-ipv6; do \
      [ ! -f /etc/freeswitch/sip_profiles/$p.xml ] || mv -f /etc/freeswitch/sip_profiles/$p.xml /etc/freeswitch/sip_profiles/$p.xml.noload; \
    done \
 && [ ! -f /etc/freeswitch/directory/default.xml ] || mv -f /etc/freeswitch/directory/default.xml /etc/freeswitch/directory/default.xml.noload \
 # ICTCore's own dialplan, trunk profile and directory, linked like the installer does.
 && ln -sf /usr/ictcore/etc/freeswitch/dialplan/ictcore.xml     /etc/freeswitch/dialplan/ictcore.xml \
 && ln -sf /usr/ictcore/etc/freeswitch/sip_profiles/ictcore.xml /etc/freeswitch/sip_profiles/ictcore.xml \
 && ln -sf /usr/ictcore/etc/freeswitch/directory/ictcore.xml    /etc/freeswitch/directory/ictcore.xml \
 && ln -sfn /usr/ictcore/etc/freeswitch/directory/fpbx_webrtc.xml /etc/freeswitch/directory/fpbx_webrtc.xml \
 # IvrMenu writes /etc/freeswitch/ivr_menus/*.xml; point it into the config
 # volume so IVRs survive the container being recreated.
 && rm -rf /etc/freeswitch/ivr_menus && ln -sfn /usr/ictcore/etc/freeswitch/ivr_conf /etc/freeswitch/ivr_menus \
 # CVE-2026-116779: chat off on every profile that loads (build fails if not),
 # and the system/bg_system API commands removed.
 && for f in /etc/freeswitch/sip_profiles/*.xml; do \
      if grep -q 'name="enable-chat"' "$f"; then \
        sed -i --follow-symlinks 's|<param name="enable-chat" value="[^"]*"/>|<param name="enable-chat" value="false"/>|' "$f"; \
      else \
        sed -i --follow-symlinks '0,/<settings>/s|<settings>|<settings>\n    <param name="enable-chat" value="false"/>|' "$f"; \
      fi; \
      grep -q 'name="enable-chat" value="false"' "$f"; \
    done \
 && (grep -q disable_system_api_commands /etc/freeswitch/vars.xml || \
     sed -i 's|</include>|  <X-PRE-PROCESS cmd="set" data="disable_system_api_commands=true"/>\n</include>|' /etc/freeswitch/vars.xml) \
 # RTP range is set at start-up from RTP_START/RTP_END; mark the params.
 && sed -i -e 's|<!-- <param name="rtp-start-port" value="[0-9]*"/> -->|<param name="rtp-start-port" value="16384"/>|' \
           -e 's|<!-- <param name="rtp-end-port" value="[0-9]*"/> -->|<param name="rtp-end-port" value="32768"/>|' $A/switch.conf.xml \
 && grep -q 'name="rtp-start-port"' $A/switch.conf.xml \
 # The event socket stock config listens on ::, and a host without IPv6 kills
 # the listener the moment it starts. ICTCore talks to it over loopback.
 && sed -i 's|name="listen-ip" value="[^"]*"|name="listen-ip" value="127.0.0.1"|' $A/event_socket.conf.xml \
 # PHP rewrites callcenter.conf.xml on every queue save and touches
 # local_stream.conf.xml after a music upload.
 && touch $A/callcenter.conf.xml \
 && mkdir -p /var/lib/freeswitch /var/log/freeswitch /var/run/freeswitch /var/cache/freeswitch \
 && chown -R freeswitch:daemon /etc/freeswitch /var/lib/freeswitch /var/log/freeswitch /var/run/freeswitch /var/cache/freeswitch /usr/share/freeswitch/sounds \
 && chown ictcore:daemon $A/callcenter.conf.xml $A/local_stream.conf.xml \
 && chmod 664 $A/callcenter.conf.xml $A/local_stream.conf.xml

# Shipped config, refreshed into the /usr/ictcore/etc volume on every start
# so an image upgrade reaches it. Generated files there are never touched.
# data/ ships logos and sample CSVs; they are copied into the data volume when
# missing, which matters when that volume is an empty host directory.
RUN cp -a /usr/ictcore/etc /usr/share/ictpbx-etc \
 && rm -f /usr/share/ictpbx-etc/ictcore.conf && rm -rf /usr/share/ictpbx-etc/ssh \
 && cp -a /usr/ictcore/data /usr/share/ictpbx-data

# ── web server and PHP ───────────────────────────────────────
COPY --from=gui /build/dist/ /usr/ictpbxx/dist/
COPY docker/httpd-ictpbx.conf /usr/share/ictpbx/httpd-ictpbx.conf
RUN rm -f /etc/httpd/conf.d/welcome.conf \
 && sed -i -E 's/^User .*/User ictcore/; s/^Group .*/Group ictcore/' /etc/httpd/conf/httpd.conf \
 && sed -i 's|^ErrorLog .*|ErrorLog /proc/self/fd/2|' /etc/httpd/conf/httpd.conf \
 && sed -i -E 's/^user = .*/user = ictcore/; s/^group = .*/group = ictcore/' /etc/php-fpm.d/www.conf \
 && (grep -qE '^listen\.acl_users' /etc/php-fpm.d/www.conf \
      && sed -i -E 's/^listen\.acl_users.*/listen.acl_users = apache,ictcore/' /etc/php-fpm.d/www.conf \
      || echo 'listen.acl_users = apache,ictcore' >> /etc/php-fpm.d/www.conf) \
 # php-fpm refuses to start if any ACL user is missing (the stock "nginx" is
 # not in this image), and php-fpm -t does not notice. Fail the build instead.
 && for u in $(sed -n -E 's/^listen\.acl_users *= *//p' /etc/php-fpm.d/www.conf | tr ',' ' '); do id -u "$u" >/dev/null; done \
 && sed -i 's|^error_log = .*|error_log = /proc/self/fd/2|' /etc/php-fpm.conf \
 && mkdir -p /run/php-fpm \
 && chown -R ictcore:ictcore /usr/ictpbxx

# ── scheduled jobs (installer step 17) ───────────────────────
# ictcore.cron's ntpdate and letsencrypt lines do not apply in a container.
# pam_loginuid fails without an audit-capable kernel context, and crond would
# then refuse to run any job.
RUN grep -v -E 'ntpdate|letsencrypt' /usr/ictcore/etc/ictcore.cron > /etc/cron.d/ictcore \
 && printf '%s\n' '# ICTPBX: load FreeSWITCH CDR CSV into MariaDB hourly' \
      '5 * * * * root /usr/bin/php /usr/ictcore/scripts/cdr_etl.php >> /var/log/ictcore/cdr_etl.log 2>&1' \
      > /etc/cron.d/ictpbx-cdr \
 && printf '%s\n' '# ICTPBX: deliver queued webhook events every minute' \
      '* * * * * ictcore /usr/bin/php /usr/ictcore/scripts/webhook_worker.php 2>&1 | grep -v "imagick" >> /var/log/ictcore/webhooks.log' \
      > /etc/cron.d/ictcore-webhooks \
 && chmod 644 /etc/cron.d/ictcore /etc/cron.d/ictpbx-cdr /etc/cron.d/ictcore-webhooks \
 && sed -i '/pam_loginuid/d' /etc/pam.d/crond

COPY docker/supervisord.conf /etc/supervisord.conf
COPY docker/entrypoint.sh /usr/local/bin/entrypoint.sh
COPY docker/wait-for-db.sh /usr/local/bin/wait-for-db.sh
COPY docker/ictpbx-fs-cli /usr/local/bin/ictpbx-fs-cli
RUN chmod +x /usr/local/bin/entrypoint.sh /usr/local/bin/wait-for-db.sh /usr/local/bin/ictpbx-fs-cli

# Databases, config and generated PBX files, recordings, voicemail and uploads.
VOLUME ["/var/lib/mysql", "/var/lib/pgsql", "/usr/ictcore/etc", "/usr/ictcore/data", "/var/lib/freeswitch"]

# 80 web panel and API. 5080 SIP for phones and softphones (there is no 5060
# listener). 5070 SIP for trunks. RTP is RTP_START-RTP_END, 16384-16583 by
# default; publish it too or calls connect with no audio.
EXPOSE 80/tcp 5080/udp 5080/tcp 5070/udp 5070/tcp 16384-16583/udp

HEALTHCHECK --interval=30s --timeout=5s --start-period=180s --retries=3 \
  CMD curl -fsS http://127.0.0.1/index.html >/dev/null

ENTRYPOINT ["/usr/local/bin/entrypoint.sh"]
CMD ["/usr/bin/supervisord", "-c", "/etc/supervisord.conf", "-n"]
