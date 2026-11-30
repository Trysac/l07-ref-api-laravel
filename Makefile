# Aforo API in PHP 8.4 + Laravel 13 (l07-ref-api-laravel). Validation targets run scripts/run_ci.py, which
# appends one devlog.v1 line to devlog/ci.jsonl. Ports: 20780 test mode, 20781 non-test probe (block 20700-20799).
SHELL := /bin/sh
.DEFAULT_GOAL := help
PY ?= python
PHP ?= php
COMPOSER ?= composer
SPEC_TAG ?= v2.0.0
SPEC_REPO ?= $(if $(wildcard ../r1-aforo-spec/.git),../r1-aforo-spec,https://github.com/Trysac/r1-aforo-spec.git)
TARGET ?= http://127.0.0.1:20780

.PHONY: help setup spec spec-sync up seed test ci e2e conformance eval load report

help: ## List targets
	@grep -hE '^[a-z-]+:.*?## ' $(MAKEFILE_LIST) | awk 'BEGIN{FS=":.*?## "}{printf "  %-12s %s\n", $$1, $$2}'

setup: spec ## Install Composer packages, pin the spec, enable the pre-push hook
	$(COMPOSER) install --no-interaction
	git config core.hooksPath .githooks

spec: ## Clone r1-aforo-spec at SPEC_TAG into .aforo-spec (read only) and install the suite
	@if [ ! -d .aforo-spec ]; then git clone --depth 1 --branch $(SPEC_TAG) $(SPEC_REPO) .aforo-spec; fi
	cd .aforo-spec && uv sync --frozen && npm ci --no-audit --no-fund && uv run --frozen python scripts/install_hurl.py

spec-sync: ## Copy the contract files from the pinned spec into resources/contract
	cp .aforo-spec/contract/openapi.yaml .aforo-spec/contract/problems.yaml .aforo-spec/contract/seed/seed-v1.json resources/contract/

up: ## Run locally in test mode on 20780 (built-in server; run `php artisan aforo:work` beside it for webhooks)
	AFORO_TEST_MODE=true AFORO_CLOCK_FIXED=2027-03-01T12:00:00Z AFORO_DB_PATH=storage/aforo.sqlite $(PHP) artisan aforo:prepare
	AFORO_TEST_MODE=true AFORO_CLOCK_FIXED=2027-03-01T12:00:00Z AFORO_DB_PATH=storage/aforo.sqlite $(PHP) -S 127.0.0.1:20780 -t public public/index.php

seed: ## Reset a running test-mode instance to the seed
	curl -fsS -X POST $(TARGET)/__test__/reset

test: ## Pest (unit, feature, arch) with the coverage gate when a driver is present
	$(PY) scripts/checks.py pest

ci: ## Full local validation (logs to devlog/ci.jsonl)
	$(PY) scripts/run_ci.py ci

e2e conformance: ## Full conformance profile (300 clients, Schemathesis, Newman)
	$(PY) scripts/run_ci.py e2e

eval: ## Acceptance layer only
	$(PY) scripts/run_ci.py eval

load: ## Race layer only
	$(PY) scripts/run_ci.py load

report: ## Regenerate docs/development-report.md from devlog/
	$(PY) scripts/devlog_report.py
