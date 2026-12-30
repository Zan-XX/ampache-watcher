@echo off
rem Runs the Ampache watcher and restarts it if it ever stops.
rem Started at boot by the scheduled task that install-tasks.cmd creates.
call "%~dp0settings.cmd"
:loop
"%PHP%" "%AW_HOME%\watcher\ampache-watch.php" "%DATA%\watch.ini" >> "%DATA%\ampache-watch.log" 2>&1
rem wait 5 seconds (ping works without a console window; timeout doesn't)
ping -n 6 127.0.0.1 >nul
goto loop
