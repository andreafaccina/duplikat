//go:build windows

package main

import (
	"context"
	"errors"
	"syscall"
	"testing"
)

func fakeServiceManager(t *testing.T) (*[]serviceStatus, *uintptr) {
	t.Helper()
	oldDispatch, oldRegister, oldReport := dispatchNativeService, registerNativeService, reportNativeService
	t.Cleanup(func() {
		dispatchNativeService, registerNativeService, reportNativeService = oldDispatch, oldRegister, oldReport
	})
	statuses := []serviceStatus{}
	var control uintptr
	registerNativeService = func(name *uint16, handler uintptr) uintptr { control = handler; return 42 }
	reportNativeService = func(handle uintptr, status *serviceStatus) { statuses = append(statuses, *status) }
	dispatchNativeService = func(table *serviceTable) uintptr {
		_, _, _ = syscall.SyscallN(table.main, 0, 0)
		return 1
	}
	return &statuses, &control
}

func TestServiceStartupShutdownAndErrorAreReportedWithoutTouchingSCM(t *testing.T) {
	statuses, control := fakeServiceManager(t)
	err := runService(func(ctx context.Context, ready func()) error {
		ready()
		_, _, _ = syscall.SyscallN(*control, 1, 0, 0, 0)
		if !errors.Is(ctx.Err(), context.Canceled) {
			t.Fatal("SCM stop did not cancel the agent")
		}
		return nil
	})
	if err != nil {
		t.Fatal(err)
	}
	states := []uint32{}
	for _, status := range *statuses {
		states = append(states, status.state)
	}
	if len(states) != 4 || states[0] != 2 || states[1] != 4 || states[2] != 3 || states[3] != 1 {
		t.Fatalf("unexpected service transitions: %v", states)
	}
	if (*statuses)[1].accepted != 5 || (*statuses)[3].win32Exit != 0 {
		t.Fatal("service controls or stopped exit status incorrect")
	}
}

func TestServiceFailureReportsNonzeroExitAndRegistrationFailureNeverStartsAgent(t *testing.T) {
	statuses, _ := fakeServiceManager(t)
	failure := errors.New("listener unavailable")
	if err := runService(func(context.Context, func()) error { return failure }); !errors.Is(err, failure) {
		t.Fatal("agent failure lost")
	}
	last := (*statuses)[len(*statuses)-1]
	if last.state != 1 || last.win32Exit != 1066 || last.specificExit != 1 {
		t.Fatal("failed service reported a clean stop")
	}
	registerNativeService = func(*uint16, uintptr) uintptr { return 0 }
	if err := runService(func(context.Context, func()) error {
		t.Fatal("agent started without a control registration")
		return nil
	}); err == nil || err.Error() != "service_control_registration_failed" {
		t.Fatal("registration failure was not reported")
	}
}
