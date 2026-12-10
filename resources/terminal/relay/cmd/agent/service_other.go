//go:build !windows

package main

import (
	"context"
	"errors"
)

func runService(run func(context.Context, func()) error) error {
	return errors.New("native_service_requires_windows")
}
