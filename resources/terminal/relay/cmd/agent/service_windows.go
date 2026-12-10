//go:build windows

package main

import (
	"context"
	"errors"
	"runtime"
	"sync"
	"syscall"
	"unsafe"
)

var serviceDLL = syscall.NewLazyDLL("advapi32.dll")
var startDispatcher = serviceDLL.NewProc("StartServiceCtrlDispatcherW")
var registerHandler = serviceDLL.NewProc("RegisterServiceCtrlHandlerExW")
var setServiceStatus = serviceDLL.NewProc("SetServiceStatus")

var dispatchNativeService = func(table *serviceTable) uintptr {
	result, _, _ := startDispatcher.Call(uintptr(unsafe.Pointer(table)))
	return result
}
var registerNativeService = func(name *uint16, handler uintptr) uintptr {
	result, _, _ := registerHandler.Call(uintptr(unsafe.Pointer(name)), handler, 0)
	return result
}
var reportNativeService = func(handle uintptr, status *serviceStatus) {
	_, _, _ = setServiceStatus.Call(handle, uintptr(unsafe.Pointer(status)))
}

type serviceTable struct {
	name *uint16
	main uintptr
}
type serviceStatus struct{ kind, state, accepted, win32Exit, specificExit, checkpoint, waitHint uint32 }

// The callbacks live until the dispatcher returns. Windows runs ServiceMain on
// a dedicated thread; controls only signal cancellation and never block SCM.
func runService(run func(context.Context, func()) error) error {
	name, _ := syscall.UTF16PtrFromString("DuplikatAgent")
	ctx, cancel := context.WithCancel(context.Background())
	defer cancel()
	var mutex sync.Mutex
	var handle uintptr
	status := serviceStatus{kind: 0x10, state: 2, checkpoint: 1, waitHint: 10000}
	var runError error
	report := func(state, accepted, exit uint32) {
		mutex.Lock()
		defer mutex.Unlock()
		status.state = state
		status.accepted = accepted
		status.win32Exit = exit
		if exit == 1066 {
			status.specificExit = 1
		}
		if state == 2 || state == 3 {
			status.checkpoint++
			status.waitHint = 10000
		} else {
			status.checkpoint = 0
			status.waitHint = 0
		}
		if handle != 0 {
			reportNativeService(handle, &status)
		}
	}
	control := syscall.NewCallback(func(code, event uint32, data, contextPointer uintptr) uintptr {
		switch code {
		case 1, 5:
			report(3, 0, 0)
			cancel()
		case 4:
			mutex.Lock()
			if handle != 0 {
				reportNativeService(handle, &status)
			}
			mutex.Unlock()
		}
		return 0
	})
	main := syscall.NewCallback(func(argc uint32, argv uintptr) uintptr {
		registered := registerNativeService(name, control)
		if registered == 0 {
			mutex.Lock()
			runError = errors.New("service_control_registration_failed")
			mutex.Unlock()
			return 0
		}
		mutex.Lock()
		handle = registered
		mutex.Unlock()
		report(2, 0, 0)
		failure := run(ctx, func() {
			if ctx.Err() == nil {
				report(4, 1|4, 0)
			}
		})
		mutex.Lock()
		runError = failure
		mutex.Unlock()
		exit := uint32(0)
		if failure != nil {
			exit = 1066
		}
		report(1, 0, exit)
		return 0
	})
	table := [2]serviceTable{{name: name, main: main}, {}}
	result := dispatchNativeService(&table[0])
	runtime.KeepAlive(&table)
	runtime.KeepAlive(name)
	if result == 0 {
		return errors.New("service_dispatcher_unavailable")
	}
	mutex.Lock()
	defer mutex.Unlock()
	return runError
}
