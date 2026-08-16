package main

import (
	"bytes"
	"context"
	"errors"
	"fmt"
	"io"
	"os"
	"os/exec"
	"path/filepath"
	"strings"
)

const rdMaxConfigBytes int64 = 256 * 1024

var (
	errRDUnsafeFile          = errors.New("unsafe non-regular or linked file")
	errRDFileTooLarge        = errors.New("file exceeds bounded read limit")
	errRDCommandOutputLarge  = errors.New("command output exceeds bounded limit")
	errRDPlatformUnsupported = errors.New("operation requires macOS")
)

type rdSafeOpenFunc func(string) (*os.File, error)

// rdReadBoundedRegular opens without following a final symlink on macOS, rejects every non-regular
// object before reading, caps memory, and checks cancellation between chunks.
func rdReadBoundedRegular(ctx context.Context, path string, limit int64) ([]byte, bool, error) {
	return rdReadBoundedRegularWith(ctx, path, limit, rdOpenRegularNoFollow)
}

func rdReadBoundedRegularWith(ctx context.Context, path string, limit int64, open rdSafeOpenFunc) ([]byte, bool, error) {
	if limit <= 0 {
		return nil, false, errRDFileTooLarge
	}
	select {
	case <-ctx.Done():
		return nil, false, ctx.Err()
	default:
	}
	f, err := open(path)
	if err != nil {
		if os.IsNotExist(err) {
			return nil, false, nil
		}
		return nil, false, err
	}
	defer f.Close()
	info, err := f.Stat()
	if err != nil {
		return nil, false, err
	}
	if !info.Mode().IsRegular() {
		return nil, false, errRDUnsafeFile
	}
	if info.Size() < 0 || info.Size() > limit {
		return nil, false, errRDFileTooLarge
	}

	var out bytes.Buffer
	out.Grow(int(info.Size()))
	buf := make([]byte, 32*1024)
	for {
		select {
		case <-ctx.Done():
			return nil, false, ctx.Err()
		default:
		}
		n, readErr := f.Read(buf)
		if n > 0 {
			if int64(out.Len()+n) > limit {
				return nil, false, errRDFileTooLarge
			}
			_, _ = out.Write(buf[:n])
		}
		if readErr == io.EOF {
			return out.Bytes(), true, nil
		}
		if readErr != nil {
			return nil, false, readErr
		}
	}
}

// rdAtomicWriteRegular never follows or overwrites a linked/special destination. The temporary file
// lives beside the target, receives its final ownership/mode before rename, and is synced first.
func rdAtomicWriteRegular(path string, data []byte, mode os.FileMode, uid, gid int) error {
	if int64(len(data)) > rdMaxConfigBytes {
		return errRDFileTooLarge
	}
	dir := filepath.Dir(path)
	if err := os.MkdirAll(dir, 0o700); err != nil {
		return err
	}
	dirInfo, err := os.Lstat(dir)
	if err != nil {
		return err
	}
	if !dirInfo.IsDir() || dirInfo.Mode()&os.ModeSymlink != 0 {
		return errRDUnsafeFile
	}
	if targetInfo, statErr := os.Lstat(path); statErr == nil {
		if !targetInfo.Mode().IsRegular() || targetInfo.Mode()&os.ModeSymlink != 0 {
			return errRDUnsafeFile
		}
	} else if !os.IsNotExist(statErr) {
		return statErr
	}

	tmp, err := os.CreateTemp(dir, ".milepost-rustdesk-*")
	if err != nil {
		return err
	}
	tmpPath := tmp.Name()
	keep := false
	defer func() {
		_ = tmp.Close()
		if !keep {
			_ = os.Remove(tmpPath)
		}
	}()
	if err := tmp.Chmod(mode); err != nil {
		return err
	}
	if uid >= 0 || gid >= 0 {
		if err := tmp.Chown(uid, gid); err != nil {
			return err
		}
	}
	if _, err := tmp.Write(data); err != nil {
		return err
	}
	if err := tmp.Sync(); err != nil {
		return err
	}
	if err := tmp.Close(); err != nil {
		return err
	}
	if err := os.Rename(tmpPath, path); err != nil {
		return err
	}
	keep = true
	return rdSyncDirectory(dir)
}

func rdAllowedUserConfigPath(path string) bool {
	return rdAllowedUserConfigPathNamed(path, "RustDesk2.toml")
}

func rdAllowedUserReadPath(path string) bool {
	return rdAllowedUserConfigPathNamed(path, "RustDesk2.toml") || rdAllowedUserConfigPathNamed(path, "RustDesk.toml")
}

func rdAllowedUserConfigPathNamed(path, name string) bool {
	home := strings.TrimSpace(os.Getenv("HOME"))
	if home == "" || !filepath.IsAbs(home) || !filepath.IsAbs(path) {
		return false
	}
	expected := filepath.Join(filepath.Clean(home), "Library", "Preferences", "com.carriez.RustDesk", name)
	return filepath.Clean(path) == expected
}

func rdInternalUserWrite(path string, source io.Reader) error {
	if !rdAllowedUserConfigPath(path) {
		return fmt.Errorf("user config path rejected")
	}
	b, err := io.ReadAll(io.LimitReader(source, rdMaxConfigBytes+1))
	if err != nil {
		return err
	}
	if int64(len(b)) > rdMaxConfigBytes {
		return errRDFileTooLarge
	}
	return rdAtomicWriteRegular(path, b, 0o600, -1, -1)
}

func rdInternalUserRead(path string, destination io.Writer) error {
	if !rdAllowedUserReadPath(path) {
		return fmt.Errorf("user config path rejected")
	}
	info, err := os.Lstat(path)
	if err != nil {
		return err
	}
	if !rdInternalUserReadMetadataAllowed(info) {
		return errRDUnsafeFile
	}
	b, exists, err := rdReadBoundedRegular(context.Background(), path, rdMaxConfigBytes)
	if err != nil {
		return err
	}
	if !exists {
		return os.ErrNotExist
	}
	_, err = destination.Write(b)
	return err
}

func rdUserMetadataAllowed(ownerUID, expectedUID int, mode os.FileMode) bool {
	return ownerUID == expectedUID && expectedUID > 0 && mode.IsRegular() && mode&os.ModeSymlink == 0 &&
		mode.Perm()&0o022 == 0
}

func rdReadAsUser(ctx context.Context, console rdConsoleContext, path string) ([]byte, bool, error) {
	exe, err := os.Executable()
	if err != nil {
		return nil, false, err
	}
	out, err := rdRunAsUser(ctx, console.UID, console.GID, console.Home, console.User,
		exe, "--internal-rustdesk-user-read", path)
	if err != nil {
		var exitErr *exec.ExitError
		if errors.As(err, &exitErr) && exitErr.ExitCode() == 3 {
			return nil, false, nil
		}
		return nil, false, err
	}
	if int64(len(out)) > rdMaxConfigBytes {
		return nil, false, errRDFileTooLarge
	}
	return []byte(out), true, nil
}

func rdUserEnvironment(home, user string) []string {
	return []string{
		"HOME=" + home,
		"USER=" + user,
		"LOGNAME=" + user,
		"PATH=/usr/bin:/bin:/usr/sbin:/sbin",
		"TMPDIR=/tmp",
	}
}
