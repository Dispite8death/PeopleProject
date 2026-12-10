@echo off
setlocal DisableDelayedExpansion
set "SCRIPT=%~dp0..\manage.py"
where py >nul 2>&1
if not errorlevel 1 (
  py -3 "%SCRIPT%" prepare %*
) else (
  where python >nul 2>&1
  if errorlevel 1 (
    echo Python 3.12 or newer is required. Install Python and reopen this window.
    set "RESULT=9009"
    goto finish
  )
  python "%SCRIPT%" prepare %*
)
set "RESULT=%ERRORLEVEL%"
:finish
if not defined CODEX_REMOTE_NO_PAUSE pause
exit /b %RESULT%
