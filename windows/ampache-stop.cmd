@echo off
rem Stops the watcher (and its watchexec) and the status page. Run as administrator.
rem Start them again with:  schtasks /Run /TN ampache-watch  and  schtasks /Run /TN ampache-status
call "%~dp0settings.cmd"
schtasks /End /TN ampache-watch >nul 2>&1
schtasks /End /TN ampache-status >nul 2>&1
"%PHP%" "%AW_HOME%\watcher\ampache-watch.php" "%DATA%\watch.ini" --stop
echo Stopped.
