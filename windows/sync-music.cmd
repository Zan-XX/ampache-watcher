@echo off
rem Windows version of sync-music: upload the music to S3, then the .ampache-sync marker LAST.
rem Only needed on the machine that holds the real files. Extra arguments go to rclone:
rem     sync-music.cmd --dry-run
setlocal
if not defined MUSIC_DIR set "MUSIC_DIR=%USERPROFILE%\Music"
if not defined MUSIC_REMOTE set "MUSIC_REMOTE=S3:my-music-bucket"

rem the marker only lives in the bucket; excluded files are left alone by sync (not deleted)
rclone sync --verbose --exclude "/.ampache-sync" %* "%MUSIC_DIR%" "%MUSIC_REMOTE%" || exit /b 1

set "DRY="
for %%a in (%*) do (
    if /i "%%~a"=="--dry-run" set "DRY=1"
    if /i "%%~a"=="-n" set "DRY=1"
)
if defined DRY (echo dry run: marker not updated & exit /b 0)

set "MARK=%TEMP%\ampache-sync-%RANDOM%.txt"
> "%MARK%" echo synced %DATE% %TIME% from %COMPUTERNAME%
rclone copyto "%MARK%" "%MUSIC_REMOTE%/.ampache-sync"
set "RC=%ERRORLEVEL%"
del "%MARK%" >nul 2>&1
if not "%RC%"=="0" exit /b %RC%
echo marker updated: other machines will rescan within a minute or two
