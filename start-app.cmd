@echo off
rem Starts the app for this PC and for devices on the same network.
cd /d "%~dp0"
set "PHPEXE=php"
for /d %%D in ("%LOCALAPPDATA%\Microsoft\WinGet\Packages\PHP.PHP.8.4*") do set "PHPEXE=%%D\php.exe"
echo Op deze pc:      http://127.0.0.1:8000
for /f %%I in ('powershell -NoProfile -Command "(Get-NetIPConfiguration | Where-Object IPv4DefaultGateway | Select-Object -First 1).IPv4Address.IPAddress"') do echo Op de koelkast:  http://%%I:8000
echo Laat dit venster open zolang je de app gebruikt.
rem OPcache keeps the compiled code in memory: about ten times faster per request.
cd public
"%PHPEXE%" -d zend_extension=opcache -d opcache.enable=1 -d opcache.enable_cli=1 -S 0.0.0.0:8000 ..\vendor\laravel\framework\src\Illuminate\Foundation\resources\server.php
pause