# Image for running the Behat scenarios of a WP-CLI package in throwaway containers.
# Its PHP version has to match the one the package's Composer dependencies were installed for.
ARG PHP_VERSION=8.3
FROM php:${PHP_VERSION}-cli

# The MariaDB client of Debian 10 cannot log in to MySQL 8 with every authentication method it
# offers for unknown users, so the image of PHP 7.2 gets a newer one from MariaDB.
RUN . /etc/os-release \
	&& if [ "${VERSION_CODENAME}" = buster ]; then \
		curl -fsSL -o /etc/apt/trusted.gpg.d/mariadb.asc https://mariadb.org/mariadb_release_signing_key.pgp \
		&& echo 'deb https://archive.mariadb.org/mariadb-10.6.27/repo/debian buster main' > /etc/apt/sources.list.d/mariadb.list; \
	fi

# Images of older PHP versions are based on Debian releases whose packages have moved to the archive.
# The extensions match those the PHP builds of shivammathur/setup-php have on the GitHub runners,
# such as pcntl, which the official images leave out, and mbstring, which they no longer build in
# from PHP 8.6 on. Build-only -dev packages are purged afterwards while keeping the shared libraries
# the compiled extensions link against.
RUN saved_apt_mark="$(apt-mark showmanual)" \
	&& runtime_packages="curl git jq less libmariadb3 mariadb-client procps sqlite3 subversion unzip vim-tiny zip" \
	&& install_packages() { \
		apt-get update && apt-get install -y --no-install-recommends \
			${runtime_packages} \
			libfreetype6-dev libjpeg-dev libonig-dev libpng-dev libzip-dev; \
	} \
	&& ( install_packages || { \
		sed -i -e 's|deb.debian.org|archive.debian.org|g' -e 's|security.debian.org|archive.debian.org|g' -e '/-updates/d' /etc/apt/sources.list \
		&& echo 'Acquire::Check-Valid-Until "false";' > /etc/apt/apt.conf.d/99archive \
		&& install_packages; \
	} ) \
	&& ( docker-php-ext-configure gd --with-freetype --with-jpeg \
		|| docker-php-ext-configure gd --with-freetype-dir=/usr --with-jpeg-dir=/usr ) \
	&& docker-php-ext-install -j"$(nproc)" exif gd mysqli pcntl pdo_mysql zip \
	&& ( php -m | grep -qi '^zend opcache$' || docker-php-ext-install -j"$(nproc)" opcache ) \
	&& ( php -m | grep -qix mbstring || docker-php-ext-install -j"$(nproc)" mbstring ) \
	&& docker-php-source delete \
	&& apt-mark auto '.*' > /dev/null \
	&& apt-mark manual ${saved_apt_mark} ${runtime_packages} > /dev/null \
	&& ldd "$(php -r 'echo ini_get("extension_dir");')"/*.so \
		| awk '/=>/ { so = $(NF-1); if (index(so, "/") != 1 || index(so, "/usr/local/") == 1) { next }; gsub("^/(usr/)?", "", so); printf "*%s\n", so }' \
		| sort -u \
		| xargs -r dpkg-query --search \
		| cut -d: -f1 \
		| sort -u \
		| xargs -r apt-mark manual > /dev/null \
	&& apt-get purge -y --auto-remove -o APT::AutoRemove::RecommendsImportant=false \
	&& rm -rf /var/lib/apt/lists/* /tmp/* /var/tmp/*

# The SQLite integration plugin needs SQLite 3.37 or later, which older Debian releases do not ship.
# PHP links to the library, so a newer build in /usr/local/lib takes the place of the system one,
# with the same options as Debian's, as PHP uses the functions they enable.
ARG SQLITE_VERSION=3540100
ARG SQLITE_YEAR=2026
ARG SQLITE_SHA3_256=b6ced585c750916b1052667239a12c25a7ff34e7f06e1e6e01ecb0427657d9c4
RUN if dpkg --compare-versions "$(dpkg-query -W -f '${Version}' libsqlite3-0)" lt 3.37; then \
		cd /tmp \
		&& curl -fsSL -o sqlite.tar.gz "https://www.sqlite.org/${SQLITE_YEAR}/sqlite-autoconf-${SQLITE_VERSION}.tar.gz" \
		&& [ "$(openssl dgst -sha3-256 -r sqlite.tar.gz | cut -d' ' -f1)" = "${SQLITE_SHA3_256}" ] \
		&& tar xzf sqlite.tar.gz \
		&& cd "sqlite-autoconf-${SQLITE_VERSION}" \
		&& CFLAGS="-O2 -DSQLITE_ALLOW_ROWID_IN_VIEW -DSQLITE_ENABLE_COLUMN_METADATA=1 -DSQLITE_ENABLE_DBPAGE_VTAB -DSQLITE_ENABLE_DBSTAT_VTAB -DSQLITE_ENABLE_FTS3 -DSQLITE_ENABLE_FTS3_PARENTHESIS -DSQLITE_ENABLE_FTS3_TOKENIZER -DSQLITE_ENABLE_FTS4 -DSQLITE_ENABLE_FTS5 -DSQLITE_ENABLE_LOAD_EXTENSION -DSQLITE_ENABLE_MATH_FUNCTIONS -DSQLITE_ENABLE_PREUPDATE_HOOK -DSQLITE_ENABLE_RTREE -DSQLITE_ENABLE_SESSION -DSQLITE_ENABLE_STMTVTAB -DSQLITE_ENABLE_UNLOCK_NOTIFY -DSQLITE_LIKE_DOESNT_MATCH_BLOBS -DSQLITE_MAX_SCHEMA_RETRY=25 -DSQLITE_SECURE_DELETE -DSQLITE_SOUNDEX -DSQLITE_USE_URI=1" \
			./configure --prefix=/usr/local --disable-static > /dev/null \
		&& make -j"$(nproc)" > /dev/null \
		&& make install > /dev/null \
		&& ldconfig \
		&& cd /tmp && rm -rf sqlite.tar.gz "sqlite-autoconf-${SQLITE_VERSION}"; \
	fi

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

# Debian releases before 12 keep commands such as `more` in /bin only, where the GitHub runners
# have them in /usr/bin as well, and scenarios refer to them there.
RUN for command in more; do \
		[ -e "/usr/bin/${command}" ] || [ ! -e "/bin/${command}" ] || ln -s "/bin/${command}" "/usr/bin/${command}"; \
	done

COPY mariadb /usr/local/bin/mariadb
