package main

import (
	"context"
	"flag"
	"fmt"
	"net"
	"net/http"
	"os"
	"os/signal"
	"syscall"
	"time"

	"duplikat/relay/internal/agent"
)

func main() {
	listen := flag.String("listen", "127.0.0.1:8091", "loopback HTTP address for the local EA")
	upstream := flag.String("upstream", "", "fixed HTTPS origin of the Duplikat streaming gateway")
	allowLocal := flag.Bool("allow-local-http", false, "allow an HTTP upstream only on loopback for development")
	configPath := flag.String("config", "", "private administrator-managed JSON configuration")
	service := flag.Bool("service", false, "run through the native Windows service manager")
	flag.Parse()
	if *configPath != "" {
		config, err := loadConfig(*configPath)
		if err != nil {
			fmt.Fprintln(os.Stderr, err)
			os.Exit(1)
		}
		if config.Listen != "" {
			*listen = config.Listen
		}
		*upstream = config.Upstream
	}
	if *service && *allowLocal {
		fmt.Fprintln(os.Stderr, "service requires HTTPS upstream")
		os.Exit(1)
	}
	host, _, err := net.SplitHostPort(*listen)
	if err != nil || host != "127.0.0.1" {
		fmt.Fprintln(os.Stderr, "agent must bind 127.0.0.1 with an explicit port")
		os.Exit(1)
	}
	handler, err := agent.New(agent.Config{Upstream: *upstream, AllowLocalHTTP: *allowLocal})
	if err != nil {
		fmt.Fprintln(os.Stderr, "invalid agent configuration:", err)
		os.Exit(1)
	}
	run := func(ctx context.Context, ready func()) error {
		defer handler.Close()
		listener, err := net.Listen("tcp", *listen)
		if err != nil {
			return fmt.Errorf("agent_listener_unavailable")
		}
		server := &http.Server{Handler: handler, ReadHeaderTimeout: 2 * time.Second, ReadTimeout: 3 * time.Second, WriteTimeout: 2 * time.Second, IdleTimeout: 30 * time.Second, MaxHeaderBytes: 8192}
		go func() {
			<-ctx.Done()
			shutdown, cancel := context.WithTimeout(context.Background(), 3*time.Second)
			defer cancel()
			_ = server.Shutdown(shutdown)
		}()
		ready()
		fmt.Fprintln(os.Stdout, "Duplikat local agent ready on", *listen, "(credentials remain in memory)")
		err = server.Serve(listener)
		if err != nil && err != http.ErrServerClosed {
			return fmt.Errorf("agent_listener_failed")
		}
		return nil
	}
	if *service {
		if err := runService(run); err != nil {
			fmt.Fprintln(os.Stderr, err)
			os.Exit(1)
		}
		return
	}
	ctx, stop := signal.NotifyContext(context.Background(), os.Interrupt, syscall.SIGTERM)
	defer stop()
	if err := run(ctx, func() {}); err != nil {
		fmt.Fprintln(os.Stderr, err)
		os.Exit(1)
	}
}
