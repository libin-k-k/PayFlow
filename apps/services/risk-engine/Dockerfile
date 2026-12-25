FROM golang:alpine AS builder

WORKDIR /src
COPY go.mod ./
RUN go mod download

COPY . .
RUN CGO_ENABLED=0 GOOS=linux go build -o /out/risk-engine ./cmd/server

FROM alpine:3.21
RUN apk add --no-cache ca-certificates
WORKDIR /app
COPY --from=builder /out/risk-engine /app/risk-engine

ENV PORT=8083
EXPOSE 8083

ENTRYPOINT ["/app/risk-engine"]
