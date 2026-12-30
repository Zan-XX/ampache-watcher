@echo off
rem Registers the watcher and the status page as scheduled tasks that start at boot,
rem with no window, running as you (no password stored). Edit settings.cmd first.
rem Run from a Command Prompt opened with "Run as administrator":
rem     install-tasks.cmd
rem Remove them with:  schtasks /Delete /TN ampache-watch /F  and  schtasks /Delete /TN ampache-status /F
setlocal
call "%~dp0settings.cmd"
net session >nul 2>&1 || (echo Please run this from a Command Prompt opened as administrator. & exit /b 1)
if not exist "%PHP%" (echo PHP not found at %PHP% - edit settings.cmd & exit /b 1)
if not exist "%DATA%\watch.ini" (echo Create %DATA%\watch.ini first, from config\watch.windows.ini.example & exit /b 1)
if not exist "%DATA%\run" mkdir "%DATA%\run"

rem /NP = run whether or not you're logged on, without storing a password (local access only)
schtasks /Create /F /TN ampache-watch  /SC ONSTART /RU "%USERDOMAIN%\%USERNAME%" /NP /RL HIGHEST /TR "\"%~dp0ampache-watch.cmd\"" || exit /b 1
schtasks /Create /F /TN ampache-status /SC ONSTART /RU "%USERDOMAIN%\%USERNAME%" /NP /RL HIGHEST /TR "\"%~dp0ampache-status.cmd\"" || exit /b 1
schtasks /Run /TN ampache-watch
schtasks /Run /TN ampache-status
echo.
echo Status page: http://127.0.0.1:8812
echo To stop both: ampache-stop.cmd
