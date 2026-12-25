.PHONY: up down test test-laravel test-go build-frontend build-go

up:
	docker compose up -d --build

down:
	docker compose down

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
