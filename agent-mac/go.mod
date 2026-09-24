// Milepost macOS agent 0.4.0 (presence, inventory, host health, and M1 Remote In readiness).
// Standard-library only: no third-party dependencies, so there is no go.sum and the build is fully
// self-contained. Targets macOS at runtime (arm64 + x86_64) but compiles/vets/tests on any OS.
module github.com/8westventures/milepost-agent-mac

go 1.21
