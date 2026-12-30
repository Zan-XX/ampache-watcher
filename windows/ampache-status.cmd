@echo off
rem Runs the status page on http://127.0.0.1:8812 and restarts it if it ever stops.
rem Started at boot by the scheduled task that install-tasks.cmd creates.
call "%~dp0settings.cmd"
set "AW_RUN=%DATA%\run"
set "AW_LIB=%DATA%"
set "AW_LOG=%DATA%\ampache-watch.log"
set "AW_DB_INI=%DATA%\db.ini"
set "AW_MUSIC=%MUSIC%"
set "AW_DISK_SCAN=%DISK_SCAN%"
:loop
"%PHP%" -S 127.0.0.1:8812 -t "%AW_HOME%\status-page" >> "%DATA%\ampache-status.log" 2>&1
ping -n 6 127.0.0.1 >nul
goto loop
