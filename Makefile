DC := docker compose
EXEC := $(DC) exec -T app

.DEFAULT_GOAL := help

help: ## Show this help
	@grep -hE '^[a-zA-Z_-]+:.*?## .*$$' $(MAKEFILE_LIST) | awk 'BEGIN {FS = ":.*?## "}; {printf "\033[36m%-22s\033[0m %s\n", $$1, $$2}'

up: ## Build and start the whole stack
	$(DC) up -d --build
	$(EXEC) php artisan migrate --seed

down: ## Stop the stack
	$(DC) down

fresh: ## Drop and rebuild the database with seed data
	$(EXEC) php artisan migrate:fresh --seed

shell: ## Shell into the app container
	$(DC) exec app bash

test: ## Run the full suite on sqlite (fast, portable)
	$(EXEC) php artisan test

test-concurrency: ## Run the row-locking / race tests against real MySQL
	$(DC) exec -T -e DB_CONNECTION=mysql -e DB_DATABASE=payments_testing app \
		php artisan test --group=concurrency

horizon: ## Tail Horizon
	$(DC) logs -f horizon

logs: ## Tail the structured payment log
	$(EXEC) tail -f storage/logs/payments-$$(date +%Y-%m-%d).log

reconcile: ## Run the provider reconciliation for the last 7 days
	$(EXEC) php artisan payments:reconcile --days=7

rates: ## Pull fresh FX rates
	$(EXEC) php artisan exchange-rates:refresh

pint: ## Format
	$(EXEC) ./vendor/bin/pint

stripe-listen: ## Forward live Stripe test webhooks into the app
	$(DC) --profile stripe up -d stripe-cli
	$(DC) logs -f stripe-cli

.PHONY: help up down fresh shell test test-concurrency horizon logs reconcile rates pint stripe-listen
