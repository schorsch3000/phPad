# phPad development tasks. `make` without a target lists them.
#
# The pre-commit hook (`make hooks` enables it) runs `make pre-commit`: static analysis, format check
# and PHPUnit, without the end-to-end tests (CI runs those). `make check` runs everything. Neither
# changes files; `make fix` applies Rector and formats everything.

SHELL := /bin/bash
.SHELLFLAGS := -eu -o pipefail -c
.DEFAULT_GOAL := help

# pretty-php cannot be installed with Composer next to PHPUnit 12 (conflicting sebastian/diff),
# so its release PHAR is downloaded and verified.
PRETTY_PHP_VERSION := v0.4.95
PRETTY_PHP_SHA256 := e2b334c6f3621ab99e90e0293f706cb4a5e25081ec12469dcad8c7ca1b7bc2e8
PRETTY_PHP := tools/pretty-php.phar

PHP_FILES = $(shell find app htdocs/index.php tests/php docker -name '*.php') $(wildcard app/bin/*)

.PHONY: help install hooks build watch up down deploy \
        check pre-commit analyse lint-php stan rector-check eslint \
        format-check format-check-php format-check-js \
        test test-php test-e2e \
        connector connector-js connector-check test-connector \
        fix rector format format-php format-js clean

help: ## list the targets
	@grep -hE '^[a-z0-9-]+:.*## ' $(MAKEFILE_LIST) | awk -F ':.*## ' '{printf "  \033[1m%-18s\033[0m %s\n", $$1, $$2}'

# --- setup -------------------------------------------------------------------

install: vendor node_modules $(PRETTY_PHP) hooks ## install all dev tools and enable the git hook

# the folders are the targets: reinstall when the lock files are newer, touch after installing
vendor: composer.json composer.lock
	composer install --no-interaction --no-progress
	@touch $@

node_modules: package.json package-lock.json
	npm ci
	@touch $@

$(PRETTY_PHP):
	@mkdir -p $(dir $@)
	curl -sSfL -o $@.tmp https://github.com/lkrms/pretty-php/releases/download/$(PRETTY_PHP_VERSION)/pretty-php.phar
	echo "$(PRETTY_PHP_SHA256)  $@.tmp" | sha256sum -c --quiet
	mv $@.tmp $@

hooks: ## enable the git hooks in .githooks/ (pre-commit runs `make pre-commit`)
	git config core.hooksPath .githooks

# --- run ---------------------------------------------------------------------

build: node_modules ## bundle the frontend into htdocs/assets (not in git; up, test-e2e and deploy build it)
	npm run build

watch: node_modules ## rebuild the frontend on every change
	npm run watch

up: build ## start the local stack on http://localhost:8080 (passwords: user / admin)
	dev/up

down: ## stop the local stack
	dev/down

deploy: ## build the frontend and copy htdocs/ and app/ to the server (DEPLOY_HOST, DEPLOY_DIR)
	dev/deploy

release-archive: ## dist/phPad-<version>.tar.gz: app/ and htdocs/ with the built frontend (version: the tag on HEAD)
	dev/release-archive "$$(git describe --tags --exact-match)"

# --- MCP connector (connector/, Go) ---------------------------------------------------

CONNECTOR_PLATFORMS := linux/amd64 linux/arm64 darwin/amd64 darwin/arm64 windows/amd64 windows/arm64
CONNECTOR_VERSION ?= $(shell git describe --tags --always --dirty 2>/dev/null || echo dev)
CONNECTOR_LDFLAGS = -s -w -X main.version=$(CONNECTOR_VERSION)
# the end-to-end tests run the connector against a browser (tests/e2e/connector.spec.js)
CONNECTOR_BIN := dev/run/phpad-mcp

connector: ## build the connector for every platform into dist/ (phpad-mcp-<os>-<arch>)
	@mkdir -p dist
	@for p in $(CONNECTOR_PLATFORMS); do \
		os=$${p%/*}; arch=$${p#*/}; ext=; [ $$os != windows ] || ext=.exe; out=dist/phpad-mcp-$$os-$$arch$$ext; \
		(cd connector && CGO_ENABLED=0 GOOS=$$os GOARCH=$$arch go build -trimpath -ldflags "$(CONNECTOR_LDFLAGS)" -o ../$$out .) || exit 1; \
		echo $$out; \
	done

$(CONNECTOR_BIN): $(shell find connector -name '*.go' -o -name 'go.*' -o -name '*.js' 2>/dev/null)
	@mkdir -p $(dir $@)
	cd connector && CGO_ENABLED=0 go build -ldflags "$(CONNECTOR_LDFLAGS)" -o ../$@ .

connector-js: node_modules ## rebundle Yjs for the connector (after updating yjs in package.json)
	node connector/js/build.mjs

connector-check: node_modules ## fail if the connector's Yjs bundle is outdated, gofmt or go vet complain
	node connector/js/build.mjs
	git diff --exit-code connector/internal/ydoc/yjs.js
	@test -z "$$(gofmt -l connector)" || { gofmt -l connector; exit 1; }
	cd connector && go vet ./...

test-connector: ## the connector's Go tests, also against a local stack it starts on :8182
	dev/test-connector

# --- checks (never change source files) -------------------------------------------

check: analyse format-check test ## everything: static analysis, format check, all tests

pre-commit: analyse format-check test-php test-js ## what the git hook runs: like check, without the e2e tests (CI runs those)

analyse: lint-php stan rector-check eslint $(if $(shell command -v go),connector-check) ## all static analysis (the connector's only with Go installed)

lint-php: ## PHP syntax check
	@for f in $(PHP_FILES); do php -l "$$f" > /dev/null || exit 1; done
	@echo "PHP syntax OK"

stan: vendor ## PHPStan, level 8
	vendor/bin/phpstan analyse --memory-limit=512M --no-progress

rector-check: vendor ## fail if Rector would change something (`make rector` applies it)
	vendor/bin/rector process --dry-run --no-progress-bar

eslint: node_modules ## ESLint for the JavaScript
	npx eslint .

format-check: format-check-php format-check-js ## fail if anything is not formatted (`make format` fixes it)

format-check-php: $(PRETTY_PHP)
	php $(PRETTY_PHP) --check

# Prettier only looks at files git knows (committed or staged): untracked notes are left alone
format-check-js: node_modules
	git ls-files -z | xargs -0 npx prettier --check --log-level warn --ignore-unknown --no-error-on-unmatched-pattern

test: test-php test-js test-connector test-e2e ## all tests

test-php: vendor ## PHPUnit
	vendor/bin/phpunit

test-js: node_modules ## Node tests of the browser's sync logic (Yjs only, no browser)
	node --test tests/js/*.test.mjs

# with Go installed, the connector is built for tests/e2e/connector.spec.js (skipped without it, except in CI)
test-e2e: build $(if $(shell command -v go),$(CONNECTOR_BIN)) ## Playwright end-to-end tests (starts its own stack on :8181)
	npx playwright test

# --- fixers (change files) ---------------------------------------------------------

fix: rector format ## apply Rector, then format everything

rector: vendor ## apply Rector's changes
	vendor/bin/rector process --no-progress-bar

format: format-php format-js ## format all files: pretty-php for PHP, Prettier for the rest

format-php: $(PRETTY_PHP)
	php $(PRETTY_PHP)

format-js: node_modules
	git ls-files -z | xargs -0 npx prettier --write --log-level warn --ignore-unknown --no-error-on-unmatched-pattern

clean: ## stop the local stack and remove test output and tool caches
	dev/down
	rm -rf dev/run test-results playwright-report .phpunit.cache
