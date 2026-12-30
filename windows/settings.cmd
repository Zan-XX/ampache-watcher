@echo off
rem Paths used by the other .cmd files in this folder. Edit to match this PC.
rem PHP       = php.exe (with extension=mysqli enabled in php.ini)
rem DATA      = folder holding watch.ini, db.ini, the logs and the live status
rem MUSIC     = music folder, or where rclone mounts the S3 bucket
rem DISK_SCAN = 0 for real files; off if the music is a mounted bucket (stops the page listing it)
set "PHP=C:\php\php.exe"
set "DATA=C:\ProgramData\ampache-watch"
set "MUSIC=%USERPROFILE%\Music"
set "DISK_SCAN=0"
set "AW_HOME=%~dp0.."
