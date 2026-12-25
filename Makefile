.PHONY: up down migrate test test-laravel test-go build-frontend build-go

up:
	docker compose up -d --build
	$(MAKE) migrate

down:
	docker compose down

migrate:
	@for i in 1 2 3 4 5 6 7 8 9 10; do \
		docker compose exec -T laravel-core php artisan migrate --force --seed && exit 0; \
		sleep 3; \
	done; \
	exit 1

test: test-laravel test-go

test-laravel:
	cd apps/backend/laravel-core && php artisan test

test-go:
	cd apps/services/payment-orchestrator && go test ./...
	cd apps/services/webhook-engine && go test ./...
	cd apps/services/risk-engine && go test ./...

build-go:
	cd apps/services/payment-orchestrator && go build ./...
	cd apps/services/webhook-engine && go build ./...
	cd apps/services/risk-engine && go build ./...

build-frontend:
	cd apps/merchant-panel && npm run build
	cd apps/control-panel && npm run build
