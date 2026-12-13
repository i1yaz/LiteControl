//go:build unix

package server

import (
	"errors"
	"fmt"
	"os"
	"os/user"
	"path/filepath"
	"strconv"
	"syscall"
)

func openConfinedRegularFile(homeRoot, username string, relParts []string, expectedUID int, explicitAllowedUIDs []uint32) (*os.File, error) {
	// Open homeRoot directory first.
	homeRootFD, err := syscall.Open(homeRoot, syscall.O_RDONLY|syscall.O_DIRECTORY|syscall.O_CLOEXEC, 0)
	if err != nil {
		return nil, mapOpenErr(err)
	}
	defer syscall.Close(homeRootFD)

	// Anchor at <homeRoot>/<username> without following a symlink for <username>.
	curFD, err := syscall.Openat(homeRootFD, username, syscall.O_RDONLY|syscall.O_DIRECTORY|syscall.O_NOFOLLOW|syscall.O_CLOEXEC, 0)
	if err != nil {
		return nil, mapOpenDirErr(err)
	}

	// Walk every intermediate directory component with O_NOFOLLOW|O_DIRECTORY.
	for i := 0; i < len(relParts)-1; i++ {
		nextFD, err := syscall.Openat(curFD, relParts[i], syscall.O_RDONLY|syscall.O_DIRECTORY|syscall.O_NOFOLLOW|syscall.O_CLOEXEC, 0)
		_ = syscall.Close(curFD)
		if err != nil {
			return nil, mapOpenDirErr(err)
		}
		curFD = nextFD
	}

	// Open leaf file with O_NOFOLLOW|O_CLOEXEC|O_NONBLOCK so FIFOs never block and symlinks fail with ELOOP.
	leafName := relParts[len(relParts)-1]
	fileFD, err := syscall.Openat(curFD, leafName, syscall.O_RDONLY|syscall.O_NOFOLLOW|syscall.O_CLOEXEC|syscall.O_NONBLOCK, 0)
	_ = syscall.Close(curFD)
	if err != nil {
		return nil, mapOpenErr(err)
	}

	// Verify file type and ownership via fstat on the already-opened FD (eliminates TOCTOU).
	var st syscall.Stat_t
	if err := syscall.Fstat(fileFD, &st); err != nil {
		_ = syscall.Close(fileFD)
		return nil, err
	}

	if (st.Mode & syscall.S_IFMT) != syscall.S_IFREG {
		_ = syscall.Close(fileFD)
		return nil, ErrNotRegularFile
	}

	if expectedUID >= 0 || len(explicitAllowedUIDs) > 0 {
		if !isAuthorizedLogOwner(st, expectedUID, explicitAllowedUIDs) {
			_ = syscall.Close(fileFD)
			return nil, fmt.Errorf("%w: file uid=%d expected=%d", ErrUnauthorizedOwner, st.Uid, expectedUID)
		}
	}

	fullPath := filepath.Join(append([]string{homeRoot, username}, relParts...)...)
	return os.NewFile(uintptr(fileFD), fullPath), nil
}

func openSystemRegularFile(filePath string) (*os.File, error) {
	cleanPath := filepath.Clean(filePath)
	fd, err := syscall.Open(cleanPath, syscall.O_RDONLY|syscall.O_NOFOLLOW|syscall.O_CLOEXEC|syscall.O_NONBLOCK, 0)
	if err != nil {
		return nil, mapOpenErr(err)
	}

	var st syscall.Stat_t
	if err := syscall.Fstat(fd, &st); err != nil {
		_ = syscall.Close(fd)
		return nil, err
	}
	if (st.Mode & syscall.S_IFMT) != syscall.S_IFREG {
		_ = syscall.Close(fd)
		return nil, ErrNotRegularFile
	}

	return os.NewFile(uintptr(fd), cleanPath), nil
}

func mapOpenDirErr(err error) error {
	// On Linux, openat(..., O_DIRECTORY|O_NOFOLLOW) returns ELOOP or ENOTDIR when a directory component is a symlink.
	if errors.Is(err, syscall.ELOOP) || errors.Is(err, syscall.ENOTDIR) {
		return fmt.Errorf("%w: %v", ErrSymlinkDetected, err)
	}
	if errors.Is(err, syscall.ENOENT) {
		return os.ErrNotExist
	}
	return err
}

func mapOpenErr(err error) error {
	if errors.Is(err, syscall.ELOOP) {
		return fmt.Errorf("%w: %v", ErrSymlinkDetected, err)
	}
	if errors.Is(err, syscall.ENOENT) {
		return os.ErrNotExist
	}
	return err
}

func isAuthorizedLogOwner(st syscall.Stat_t, expectedUID int, explicitAllowedUIDs []uint32) bool {
	if len(explicitAllowedUIDs) > 0 {
		for _, uid := range explicitAllowedUIDs {
			if st.Uid == uid {
				return true
			}
		}
		return false
	}

	if expectedUID >= 0 && st.Uid == uint32(expectedUID) {
		return true
	}

	// OpenLiteSpeed writes vhost logs as root on startup (must not be a hardlink) or as nobody/lsadm.
	if st.Uid == 0 && st.Nlink == 1 {
		return true
	}

	for _, svcUser := range []string{"nobody", "lsadm"} {
		if u, err := user.Lookup(svcUser); err == nil {
			if parsed, err := strconv.ParseUint(u.Uid, 10, 32); err == nil && st.Uid == uint32(parsed) {
				return true
			}
		}
	}

	return false
}
