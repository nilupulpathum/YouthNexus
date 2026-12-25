@echo off
setlocal EnableDelayedExpansion

set "PROJECT_DIR=%~dp0"
set "MYSQL_DIR=C:\xampp\mysql\bin"
set "MYSQL_EXE=%MYSQL_DIR%\mysqld.exe"
set "MYSQLADMIN_EXE=%MYSQL_DIR%\mysqladmin.exe"
set "PHP_EXE=C:\xampp\php\php.exe"
set "APP_URL=http://localhost:8097/_demo_logins.php"

if not exist "%MYSQL_EXE%" (
    echo [ERROR] MySQL was not found at "%MYSQL_EXE%".
    echo Install XAMPP in C:\xampp or update the paths at the top of run-local.bat.
    pause
    exit /b 1
)

if not exist "%PHP_EXE%" (
    echo [ERROR] PHP was not found at "%PHP_EXE%".
    echo Install XAMPP in C:\xampp or update the paths at the top of run-local.bat.
    pause
    exit /b 1
)

netstat -ano | findstr /r /c:":3306 .*LISTENING" >nul
if errorlevel 1 (
    echo Starting MySQL...
    start "YouthNexus MySQL" /D "%MYSQL_DIR%" "%MYSQL_EXE%" --console
) else (
    echo MySQL is already listening on port 3306.
)

echo Waiting for MySQL to accept connections...
set "READY=0"
for /l %%i in (1,1,30) do (
    "%MYSQLADMIN_EXE%" -u root ping >nul 2>&1
    if not errorlevel 1 (
        set "READY=1"
    )
    if "!READY!"=="1" (
        echo MySQL is up.
        goto :mysql_ready
    )
    timeout /t 1 /nobreak >nul
)
echo [ERROR] MySQL did not answer within 30 seconds. Check the "YouthNexus MySQL" window for errors.
pause
exit /b 1
:mysql_ready

netstat -ano | findstr /r /c:":8097 .*LISTENING" >nul
if errorlevel 1 (
    echo Starting YouthNexus at http://localhost:8097 ...
    start "YouthNexus App" /D "%PROJECT_DIR%" "%PHP_EXE%" -S localhost:8097 -t public router.php
) else (
    echo YouthNexus is already listening on port 8097.
)

echo Waiting for the app to respond...
set "READY=0"
for /l %%i in (1,1,30) do (
    for /f %%c in ('curl.exe -s -o nul -w "%%{http_code}" "%APP_URL%" 2^>nul') do set "CODE=%%c"
    if "!CODE!"=="200" (
        set "READY=1"
    )
    if "!READY!"=="1" (
        echo App is responding with HTTP 200.
        goto :app_ready
    )
    timeout /t 1 /nobreak >nul
)
echo [ERROR] The app did not answer within 30 seconds. Check the "YouthNexus App" window for errors.
pause
exit /b 1
:app_ready

start "" "%APP_URL%"
echo Local login opened: %APP_URL%
echo.
echo Both services are running. You can close this window; MySQL and the app keep running.
pause
endlocal
