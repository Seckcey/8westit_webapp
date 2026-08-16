//go:build !darwin

package main

import (
	"context"
	"os"
)

func rdRootOwnership() (int, int)  { return -1, -1 }
func rdEffectiveUID() int          { return 0 }
func rdSyncDirectory(string) error { return nil }

func rdOpenRegularNoFollow(path string) (*os.File, error) {
	before, err := os.Lstat(path)
	if err != nil {
		return nil, err
	}
	if !before.Mode().IsRegular() || before.Mode()&os.ModeSymlink != 0 {
		return nil, errRDUnsafeFile
	}
	f, err := os.Open(path)
	if err != nil {
		return nil, err
	}
	after, err := f.Stat()
	if err != nil || !os.SameFile(before, after) {
		_ = f.Close()
		if err != nil {
			return nil, err
		}
		return nil, errRDUnsafeFile
	}
	return f, nil
}

func rdArtifactMetadataSafe(info os.FileInfo) bool {
	// Ownership and Unix mode enforcement is a Darwin runtime control. Windows and
	// other development hosts cannot faithfully represent the root-owned app bundle
	// metadata that is checked by safeio_darwin.go, so keep this as a portable seam
	// for layout and trust-pipeline tests.
	return true
}

func rdInternalUserReadMetadataAllowed(info os.FileInfo) bool {
	return info.Mode().IsRegular() && info.Mode()&os.ModeSymlink == 0
}

func rdRunAsUser(context.Context, int, int, string, string, string, ...string) (string, error) {
	return "", errRDPlatformUnsupported
}

func rdWriteAsUser(context.Context, int, int, string, string, string, []byte) error {
	return errRDPlatformUnsupported
}
