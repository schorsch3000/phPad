# phPad development tasks. `make` without a target lists them.
#
# The pre-commit hook (`make hooks` enables it) runs `make check`. It only checks and never changes
# files; `make fix` applies Rector and formats everything.

SHELL := /bin/bash
.SHELLFLAGS := -eu -o pipefail -c
.DEFAULT_GOAL := help

# pretty-php cannot be installed with Composer next to PHPUnit 12 (conflicting sebastian/diff),
# so its release PHAR is downloaded and verified.
PRETTY_PHP_VERSION := v0.4.95
PRETTY_PHP_SHA256 := e2b334c6f3621ab99e90e0293f706cb4a5e25081ec12469dcad8c7ca1b7bc2e8
PRETTY_PHP := tools/pretty-php.phar

PHP_FILES = $(shell find app htdocs/index.php tests/php -name '*.php') $(wildcard app/bin/*)

.PHONY: help install hooks build watch up down deploy \
        check analyse lint-php stan rector-check eslint \
        format-check format-check-php format-check-js build-check \
        test test-php test-e2e \
        fix rector format format-php format-js clean

help: ## list the targets
	@grep -hE '^[a-z0-9-]+:.*## ' $(MAKEFILE_LIST) | awk -F ':.*## ' '{printf "  \033[1m%-18s\033[0m %s\n", $$1, $$2}'

# --- setup -------------------------------------------------------------------

install: vendor/.installed node_modules/.installed $(PRETTY_PHP) hooks ## install all dev tools and enable the git hook

vendor/.installed: composer.json composer.lock
	composer install --no-interaction --no-progress
	@touch $@

node_modules/.installed: package.json package-lock.json
	npm ci
	@touch $@

$(PRETTY_PHP):
	@mkdir -p $(dir $@)
	curl -sSfL -o $@.tmp https://github.com/lkrms/pretty-php/releases/download/$(PRETTY_PHP_VERSION)/pretty-php.phar
	echo "$(PRETTY_PHP_SHA256)  $@.tmp" | sha256sum -c --quiet
	mv $@.tmp $@

hooks: ## enable the git hooks in .githooks/ (pre-commit runs `make check`)
	git config core.hooksPath .githooks

# --- run ---------------------------------------------------------------------

build: node_modules/.installed ## bundle the frontend into htdocs/assets (commit the result)
	npm run build

watch: node_modules/.installed ## rebuild the frontend on every change
	npm run watch

up: ## start the local stack on http://localhost:8080 (passwords: user / admin)
	dev/up

down: ## stop the local stack
	dev/down

deploy: ## copy htdocs/ and app/ to the server (DEPLOY_HOST, DEPLOY_DIR)
	dev/deploy

# --- checks (never change files, except build-check rebuilding htdocs/assets) ---

check: analyse format-check build-check test ## everything: static analysis, format check, all tests

analyse: lint-php stan rector-check eslint ## all static analysis

lint-php: ## PHP syntax check
	@for f in $(PHP_FILES); do php -l "$$f" > /dev/null || exit 1; done
	@echo "PHP syntax OK"

stan: vendor/.installed ## PHPStan, level 8
	vendor/bin/phpstan analyse --memory-limit=512M --no-progress

rector-check: vendor/.installed ## fail if Rector would change something (`make rector` applies it)
	vendor/bin/rector process --dry-run --no-progress-bar

eslint: node_modules/.installed ## ESLint for the JavaScript
	npx eslint .

format-check: format-check-php format-check-js ## fail if anything is not formatted (`make format` fixes it)

format-check-php: $(PRETTY_PHP)
	php $(PRETTY_PHP) --check

format-check-js: node_modules/.installed
	npx prettier --check --log-level warn .

build-check: node_modules/.installed ## fail if the committed frontend build is out of date
	@npm run --silent build > /dev/null 2>&1 || npm run build
	@# compare against the index, so staged build output counts as up to date (the pre-commit case)
	@if ! git diff --quiet -- htdocs/assets || [ -n "$$(git ls-files --others --exclude-standard -- htdocs/assets)" ]; then \
		echo "htdocs/assets is out of date: the fresh build differs. Add the rebuilt files to your commit."; \
		git status --short -- htdocs/assets; exit 1; \
	fi
	@echo "Frontend build is up to date"

test: test-php test-e2e ## all tests

test-php: vendor/.installed ## PHPUnit
	vendor/bin/phpunit

test-e2e: node_modules/.installed ## Playwright end-to-end tests (starts its own stack on :8181)
	npx playwright test

# --- fixers (change files) ---------------------------------------------------------

fix: rector format ## apply Rector, then format everything

rector: vendor/.installed ## apply Rector's changes
	vendor/bin/rector process --no-progress-bar

format: format-php format-js ## format all files: pretty-php for PHP, Prettier for the rest

format-php: $(PRETTY_PHP)
	php $(PRETTY_PHP)

format-js: node_modules/.installed
	npx prettier --write --log-level warn .

clean: ## stop the local stack and remove test output and tool caches
	dev/down
	rm -rf dev/run test-results playwright-report .phpunit.cache
