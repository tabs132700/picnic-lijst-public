@echo off
rem Logs the app in to Picnic again. Picnic sends a code by sms or e-mail.
cd /d "%~dp0"
set "PHPEXE=php"
for /d %%D in ("%LOCALAPPDATA%\Microsoft\WinGet\Packages\PHP.PHP.8.4*") do set "PHPEXE=%%D\php.exe"
"%PHPEXE%" artisan picnic:login
pause
