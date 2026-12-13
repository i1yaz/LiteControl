//go:build !unix

package server

import (
	"fmt"
	"os"
	"path/filepath"
)

func openConfinedRegularFile(homeRoot, username string, relParts []string, _ int, _ []uint32) (*os.File, error) {
	// Verify homeRoot/username is not a symlink.
	cur := filepath.Join(homeRoot, username)
	info, err := os.Lstat(cur)
	if err != nil {
		return nil, err
	}
	if info.Mode()&os.ModeSymlink != 0 {
		return nil, fmt.Errorf("%w: %s", ErrSymlinkDetected, cur)
	}
	if !info.IsDir() {
		return nil, fmt.Errorf("tenant home is not a directory: %s", cur)
	}

	// Walk every intermediate directory component with Lstat.
	for i := 0; i < len(relParts)-1; i++ {
		cur = filepath.Join(cur, relParts[i])
		info, err = os.Lstat(cur)
		if err != nil {
			return nil, err
		}
		if info.Mode()&os.ModeSymlink != 0 {
			return nil, fmt.Errorf("%w: %s", ErrSymlinkDetected, cur)
		}
		if !info.IsDir() {
			return nil, fmt.Errorf("path component is not a directory: %s", cur)
		}
	}

	// Verify leaf file is not a symlink and is a regular file.
	leaf := filepath.Join(cur, relParts[len(relParts)-1])
	info, err = os.Lstat(leaf)
	if err != nil {
		return nil, err
	}
	if info.Mode()&os.ModeSymlink != 0 {
		return nil, fmt.Errorf("%w: %s", ErrSymlinkDetected, leaf)
	}
	if !info.Mode().IsRegular() {
		return nil, fmt.Errorf("%w: %s", ErrNotRegularFile, leaf)
	}

	f, err := os.Open(leaf)
	if err != nil {
		return nil, err
	}
	fInfo, err := f.Stat()
	if err != nil {
		_ = f.Close()
		return nil, err
	}
	if !fInfo.Mode().IsRegular() {
		_ = f.Close()
		return nil, fmt.Errorf("%w: %s", ErrNotRegularFile, leaf)
	}
	return f, nil
}

func openSystemRegularFile(filePath string) (*os.File, error) {
	cleanPath := filepath.Clean(filePath)
	info, err := os.Lstat(cleanPath)
	if err != nil {
		return nil, err
	}
	if info.Mode()&os.ModeSymlink != 0 {
		return nil, fmt.Errorf("%w: %s", ErrSymlinkDetected, cleanPath)
	}
	if !info.Mode().IsRegular() {
		return nil, fmt.Errorf("%w: %s", ErrNotRegularFile, cleanPath)
	}
	return os.Open(cleanPath)
}
