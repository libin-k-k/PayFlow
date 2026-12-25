package resilience

import "context"

type Policy interface {
	Execute(ctx context.Context, fn func(context.Context) error) error
}

type PassThroughPolicy struct{}

func (PassThroughPolicy) Execute(ctx context.Context, fn func(context.Context) error) error {
	return fn(ctx)
}
