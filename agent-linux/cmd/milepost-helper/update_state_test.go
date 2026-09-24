package main

import (
	"errors"
	"testing"
	"time"
)

type fakeUpdateOps struct {
	now                  time.Time
	version              string
	pkg                  string
	installTargetErr     error
	installRollbackErr   error
	restartFailures      int
	preventActive        bool
	active               bool
	binaryVersion        string
	reportedVersion      string
	identityErr          error
	ackAfter             int
	sleeps               int
	installs             []string
	persisted            []string
	commits              int
	restores             int
	commitErr            error
	restoreErr           error
	finishFailures       int
	finishErrors         []error
	persistFailurePhase  string
	persistFailures      int
	persistFailurePhases map[string]int
	durablePhase         string
	finished             *updateTransaction
}

func (f *fakeUpdateOps) Now() time.Time                   { return f.now }
func (f *fakeUpdateOps) Sleep(d time.Duration)            { f.now = f.now.Add(d); f.sleeps++ }
func (f *fakeUpdateOps) Current() (string, string, error) { return f.version, f.pkg, nil }
func (f *fakeUpdateOps) Install(path string) error {
	f.installs = append(f.installs, path)
	if path == stagedPackage {
		if f.installTargetErr != nil {
			return f.installTargetErr
		}
		f.version = "0.3.0"
		f.pkg = "0.3.0-1"
		f.binaryVersion = "0.3.0"
		return nil
	}
	if f.installRollbackErr != nil {
		return f.installRollbackErr
	}
	f.version = "0.2.0"
	f.pkg = "0.2.0-1"
	f.binaryVersion = "0.2.0"
	f.identityErr = nil
	f.preventActive = false
	return nil
}
func (f *fakeUpdateOps) Restart() error {
	if f.restartFailures > 0 {
		f.restartFailures--
		return errors.New("restart")
	}
	f.active = !f.preventActive
	return nil
}
func (f *fakeUpdateOps) Active() bool { return f.active }
func (f *fakeUpdateOps) BinaryVersion() (string, error) {
	if f.reportedVersion != "" {
		return f.reportedVersion, nil
	}
	return f.binaryVersion, nil
}
func (f *fakeUpdateOps) IdentityMatches(updateTransaction) error { return f.identityErr }
func (f *fakeUpdateOps) Acknowledged(updateTransaction) bool {
	return f.ackAfter >= 0 && f.sleeps >= f.ackAfter
}
func (f *fakeUpdateOps) Persist(tx updateTransaction) error {
	f.persisted = append(f.persisted, tx.Phase)
	if f.persistFailurePhases != nil && f.persistFailurePhases[tx.Phase] > 0 {
		f.persistFailurePhases[tx.Phase]--
		return errors.New("persist")
	}
	if tx.Phase == f.persistFailurePhase && f.persistFailures > 0 {
		f.persistFailures--
		return errors.New("persist")
	}
	f.durablePhase = tx.Phase
	return nil
}
func (f *fakeUpdateOps) Commit(updateTransaction) error       { f.commits++; return f.commitErr }
func (f *fakeUpdateOps) RestorePrior(updateTransaction) error { f.restores++; return f.restoreErr }
func (f *fakeUpdateOps) Finish(tx updateTransaction) error {
	if len(f.finishErrors) > 0 {
		err := f.finishErrors[0]
		f.finishErrors = f.finishErrors[1:]
		if err != nil {
			return err
		}
	}
	if f.finishFailures > 0 {
		f.finishFailures--
		return errors.New("finish")
	}
	copy := tx
	f.finished = &copy
	return nil
}

func baseUpdate(now time.Time) updateTransaction {
	return updateTransaction{Schema: "milepost.linux_update_transaction.v1", Nonce: "0123456789abcdef0123456789abcdef", Phase: "staged", PriorVersion: "0.2.0", PriorPackage: "0.2.0-1", TargetVersion: "0.3.0", TargetPackage: "0.3.0-1", NotBefore: now.Unix(), Deadline: now.Add(time.Minute).Unix()}
}

func TestUpdateSupervisorCommitsOnlyAfterHeartbeat(t *testing.T) {
	now := time.Unix(1800000000, 0)
	tx := baseUpdate(now)
	ops := &fakeUpdateOps{now: now, version: "0.2.0", pkg: "0.2.0-1", binaryVersion: "0.2.0", active: true, ackAfter: 1}
	if err := runUpdateSupervisor(&tx, ops); err != nil {
		t.Fatal(err)
	}
	if ops.finished == nil || ops.finished.Outcome != "updated" || ops.commits != 1 {
		t.Fatalf("finished=%+v commits=%d", ops.finished, ops.commits)
	}
	if len(ops.installs) != 1 || ops.installs[0] != stagedPackage {
		t.Fatalf("installs=%v", ops.installs)
	}
}

func TestUpdateSupervisorRollsBackFailures(t *testing.T) {
	cases := []struct {
		name      string
		configure func(*fakeUpdateOps)
	}{
		{"install", func(o *fakeUpdateOps) { o.installTargetErr = errors.New("install") }},
		{"restart", func(o *fakeUpdateOps) { o.restartFailures = 1 }},
		{"inactive", func(o *fakeUpdateOps) { o.preventActive = true }},
		{"running version", func(o *fakeUpdateOps) { o.reportedVersion = "0.2.0" }},
		{"identity", func(o *fakeUpdateOps) { o.identityErr = errors.New("identity") }},
		{"heartbeat deadline", func(o *fakeUpdateOps) { o.ackAfter = -1 }},
	}
	for _, tc := range cases {
		t.Run(tc.name, func(t *testing.T) {
			now := time.Unix(1800000000, 0)
			tx := baseUpdate(now)
			ops := &fakeUpdateOps{now: now, version: "0.2.0", pkg: "0.2.0-1", binaryVersion: "0.2.0", active: true, ackAfter: 0}
			tc.configure(ops)
			if err := runUpdateSupervisor(&tx, ops); err != nil {
				t.Fatal(err)
			}
			if ops.finished == nil || ops.finished.Outcome != "rolled_back" {
				t.Fatalf("finished=%+v installs=%v", ops.finished, ops.installs)
			}
		})
	}
}

func TestUpdateSupervisorRecoversInterruptedPhases(t *testing.T) {
	now := time.Unix(1800000000, 0)
	t.Run("target committed", func(t *testing.T) {
		tx := baseUpdate(now)
		tx.Phase = "installing"
		ops := &fakeUpdateOps{now: now, version: "0.3.0", pkg: "0.3.0-1", binaryVersion: "0.3.0", active: true, ackAfter: 0}
		if err := runUpdateSupervisor(&tx, ops); err != nil {
			t.Fatal(err)
		}
		if len(ops.installs) != 0 || ops.finished.Outcome != "updated" {
			t.Fatalf("installs=%v finished=%+v", ops.installs, ops.finished)
		}
	})
	t.Run("target uncertain", func(t *testing.T) {
		tx := baseUpdate(now)
		tx.Phase = "installing"
		ops := &fakeUpdateOps{now: now, version: "0.2.0", pkg: "0.2.0-1", binaryVersion: "0.2.0", active: true, ackAfter: 0}
		if err := runUpdateSupervisor(&tx, ops); err != nil {
			t.Fatal(err)
		}
		if ops.finished.Outcome != "rolled_back" || len(ops.installs) != 0 {
			t.Fatalf("installs=%v finished=%+v", ops.installs, ops.finished)
		}
	})
}

func TestExpiredStagedUpdateNeverInstallsCandidate(t *testing.T) {
	now := time.Unix(1800000000, 0)
	tx := baseUpdate(now)
	tx.NotBefore = now.Add(2 * time.Minute).Unix()
	tx.Deadline = now.Add(time.Minute).Unix()
	ops := &fakeUpdateOps{now: now, version: "0.2.0", pkg: "0.2.0-1", binaryVersion: "0.2.0", active: true, ackAfter: 0}
	if err := runUpdateSupervisor(&tx, ops); err != nil {
		t.Fatal(err)
	}
	if ops.finished == nil || ops.finished.Outcome != "rolled_back" || len(ops.installs) != 0 {
		t.Fatalf("expired staged update mutated package: finish=%+v installs=%v", ops.finished, ops.installs)
	}
}

func TestRollbackFailureStaysActiveForManualRecovery(t *testing.T) {
	now := time.Unix(1800000000, 0)
	tx := baseUpdate(now)
	ops := &fakeUpdateOps{now: now, version: "0.2.0", pkg: "0.2.0-1", binaryVersion: "0.2.0", active: true, ackAfter: 0, installTargetErr: errors.New("target"), restartFailures: 1}
	if err := runUpdateSupervisor(&tx, ops); err == nil {
		t.Fatal("rollback failure reported success")
	}
	if tx.Phase != "rollback_failed" || ops.finished != nil {
		t.Fatalf("tx=%+v finished=%+v", tx, ops.finished)
	}
}

func TestCommitFailureRollsBackFromSeparatePriorArtifact(t *testing.T) {
	now := time.Unix(1800000000, 0)
	tx := baseUpdate(now)
	ops := &fakeUpdateOps{now: now, version: "0.2.0", pkg: "0.2.0-1", binaryVersion: "0.2.0", active: true, ackAfter: 0, commitErr: errors.New("metadata fsync")}
	if err := runUpdateSupervisor(&tx, ops); err != nil {
		t.Fatal(err)
	}
	if ops.finished == nil || ops.finished.Outcome != "rolled_back" || ops.restores != 1 {
		t.Fatalf("finish=%+v restores=%d installs=%v", ops.finished, ops.restores, ops.installs)
	}
	if len(ops.installs) != 2 || ops.installs[0] != stagedPackage || ops.installs[1] != priorPackage {
		t.Fatalf("rollback did not use retained prior artifact: %v", ops.installs)
	}
}

func TestCompletedPhaseMakesFinalizeCrashRecoveryIdempotent(t *testing.T) {
	now := time.Unix(1800000000, 0)
	tx := baseUpdate(now)
	ops := &fakeUpdateOps{now: now, version: "0.2.0", pkg: "0.2.0-1", binaryVersion: "0.2.0", active: true, ackAfter: 0, finishFailures: 1}
	if err := runUpdateSupervisor(&tx, ops); err == nil {
		t.Fatal("injected finalize failure was not returned")
	}
	if tx.Phase != "completed" || ops.commits != 1 {
		t.Fatalf("terminal phase was not durable before finalize: tx=%+v commits=%d", tx, ops.commits)
	}
	if err := runUpdateSupervisor(&tx, ops); err != nil {
		t.Fatal(err)
	}
	if ops.commits != 1 || ops.restores != 0 || ops.finished == nil || ops.finished.Outcome != "updated" {
		t.Fatalf("terminal recovery repeated mutation: commits=%d restores=%d finish=%+v", ops.commits, ops.restores, ops.finished)
	}
}

func TestCandidateHelperRestartFailureRollsBackRetainedPrior(t *testing.T) {
	now := time.Unix(1800000000, 0)
	tx := baseUpdate(now)
	ops := &fakeUpdateOps{now: now, version: "0.2.0", pkg: "0.2.0-1", binaryVersion: "0.2.0", active: true, ackAfter: 0,
		finishErrors: []error{errHelperReload, nil}}
	if err := runUpdateSupervisor(&tx, ops); err != nil {
		t.Fatal(err)
	}
	if ops.finished == nil || ops.finished.Outcome != "rolled_back" || ops.restores != 1 ||
		len(ops.installs) != 2 || ops.installs[1] != priorPackage {
		t.Fatalf("failed candidate helper did not roll back: finish=%+v restores=%d installs=%v", ops.finished, ops.restores, ops.installs)
	}
}

func TestPriorHelperRestartFailureRequiresManualRecovery(t *testing.T) {
	now := time.Unix(1800000000, 0)
	tx := baseUpdate(now)
	ops := &fakeUpdateOps{now: now, version: "0.2.0", pkg: "0.2.0-1", binaryVersion: "0.2.0", active: true, ackAfter: 0,
		installTargetErr: errors.New("candidate install"), finishErrors: []error{errHelperReload}}
	if err := runUpdateSupervisor(&tx, ops); err == nil {
		t.Fatal("prior helper readiness failure reported a terminal rollback")
	}
	if tx.Phase != "rollback_failed" || tx.Outcome != "manual_recovery_required" || ops.finished != nil {
		t.Fatalf("prior helper readiness failure was not retained: tx=%+v finish=%+v", tx, ops.finished)
	}
}

func TestCompletedPhasePersistFailureUsesRetainedPriorArtifact(t *testing.T) {
	now := time.Unix(1800000000, 0)
	tx := baseUpdate(now)
	ops := &fakeUpdateOps{now: now, version: "0.2.0", pkg: "0.2.0-1", binaryVersion: "0.2.0", active: true, ackAfter: 0,
		persistFailurePhase: "completed", persistFailures: 1}
	if err := runUpdateSupervisor(&tx, ops); err != nil {
		t.Fatal(err)
	}
	if ops.finished == nil || ops.finished.Outcome != "rolled_back" || ops.restores != 1 || len(ops.installs) != 2 || ops.installs[1] != priorPackage {
		t.Fatalf("persist failure did not recover with prior artifact: finish=%+v restores=%d installs=%v", ops.finished, ops.restores, ops.installs)
	}
}

func TestRollbackIntentPersistenceFailureStopsBeforePriorInstall(t *testing.T) {
	now := time.Unix(1800000000, 0)
	tx := baseUpdate(now)
	ops := &fakeUpdateOps{now: now, version: "0.2.0", pkg: "0.2.0-1", binaryVersion: "0.2.0", active: true, ackAfter: 0,
		persistFailurePhases: map[string]int{"completed": 1, "rolling_back": 1}}
	if err := runUpdateSupervisor(&tx, ops); err == nil {
		t.Fatal("rollback continued after its intent failed to persist")
	}
	if ops.durablePhase != "committing" || len(ops.installs) != 1 || ops.installs[0] != stagedPackage || ops.restores != 0 {
		t.Fatalf("rollback mutated package with stale durable phase: durable=%q installs=%v restores=%d", ops.durablePhase, ops.installs, ops.restores)
	}
}

func TestRecoveredCommitWithPriorInstalledRollsBackInsteadOfCompleting(t *testing.T) {
	now := time.Unix(1800000000, 0)
	tx := baseUpdate(now)
	tx.Phase = "committing"
	ops := &fakeUpdateOps{now: now, version: "0.2.0", pkg: "0.2.0-1", binaryVersion: "0.2.0", active: true, ackAfter: 0}
	if err := runUpdateSupervisor(&tx, ops); err != nil {
		t.Fatal(err)
	}
	if ops.finished == nil || ops.finished.Outcome != "rolled_back" || ops.commits != 0 || ops.restores != 1 {
		t.Fatalf("stale committing phase falsely completed: finish=%+v commits=%d restores=%d", ops.finished, ops.commits, ops.restores)
	}
}

func TestHelperReloadDecisionIsBoundedAndVersionTied(t *testing.T) {
	now := time.Unix(1800000000, 0)
	marker := helperReloadMarker{Schema: "milepost.linux_helper_reload.v1", Nonce: "0123456789abcdef0123456789abcdef",
		JobKey: "aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa", Version: "0.3.0", Deadline: now.Add(time.Minute).Unix()}
	if action, err := helperReloadDecision(marker, now, "0.2.0"); err != nil || action != "restart" {
		t.Fatalf("old helper decision=%q err=%v", action, err)
	}
	if action, err := helperReloadDecision(marker, now, "0.3.0"); err != nil || action != "clear" {
		t.Fatalf("target helper decision=%q err=%v", action, err)
	}
	if action, err := helperReloadDecision(marker, now.Add(2*time.Minute), "0.2.0"); err != nil || action != "expired" {
		t.Fatalf("expired helper decision=%q err=%v", action, err)
	}
	if action, err := helperReloadDecision(marker, now.Add(2*time.Minute), "0.3.0"); err != nil || action != "expired" {
		t.Fatalf("late matching helper incorrectly acknowledged reload: decision=%q err=%v", action, err)
	}
	marker.JobKey = "bad"
	if _, err := helperReloadDecision(marker, now, "0.2.0"); err == nil {
		t.Fatal("invalid reload marker accepted")
	}
}
