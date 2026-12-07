SHELL := /bin/sh
COMPOSE ?= docker compose

.PHONY: help init build rebuild up down restart ps logs web-logs worker-logs check secrets password shell ytdlp-update

help:
	@printf '%s\n' \
		'make init          create ./data before the first start' \
		'make build         build the Docker image' \
		'make rebuild       rebuild without the build cache' \
		'make up            build and start web + worker in the background' \
		'make down          stop and remove the containers' \
		'make restart       restart the containers' \
		'make ps            show container status' \
		'make logs          follow all logs' \
		'make web-logs      follow web logs' \
		'make worker-logs   follow worker/daemon logs' \
		'make check         run bin/check.php in the web container' \
		'make secrets       print the generated web/API credentials' \
		'make password      generate and save a new web password' \
		'make shell         open a shell in the web container' \
		'make ytdlp-update  rebuild with the latest yt-dlp release'

init:
	@mkdir -p data

build: init
	$(COMPOSE) build

rebuild: init
	$(COMPOSE) build --no-cache

up: init
	$(COMPOSE) up -d --build

down:
	$(COMPOSE) down

restart:
	$(COMPOSE) restart

ps:
	$(COMPOSE) ps

logs:
	$(COMPOSE) logs -f --tail=100

web-logs:
	$(COMPOSE) logs -f --tail=100 web

worker-logs:
	$(COMPOSE) logs -f --tail=100 worker

check:
	$(COMPOSE) exec -u www-data web php bin/check.php

secrets:
	@cat data/SECRETS.txt

password:
	$(COMPOSE) exec -u www-data web php bin/hash-password.php --generate --write

shell:
	$(COMPOSE) exec web sh

ytdlp-update:
	YTDLP_VERSION=latest $(COMPOSE) build --build-arg YTDLP_VERSION=latest
	$(COMPOSE) up -d
