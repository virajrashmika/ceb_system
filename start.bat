@echo off
rem Double-click this file to open the CEB System.
rem It starts MySQL and Apache when they are not running, makes one backup a day,
rem and opens the site. XAMPP must be in C:\xampp.
title CEB System
cd /d "%~dp0"
set "XAMPP=C:\xampp"
set "BACKUPS=%XAMPP%\ceb_backups"

rem ---- MySQL -----------------------------------------------------------------
tasklist /fi "imagename eq mysqld.exe" | find /i "mysqld.exe" >nul
if errorlevel 1 (
    echo Starting MySQL...
    start "MySQL" /min /d "%XAMPP%" "%XAMPP%\mysql\bin\mysqld.exe" --defaults-file="%XAMPP%\mysql\bin\my.ini" --standalone
)

set tries=0
:waitmysql
"%XAMPP%\mysql\bin\mysqladmin.exe" -u root --connect-timeout=2 ping >nul 2>&1
if not errorlevel 1 goto mysqlready
set /a tries+=1
if %tries% geq 20 (
    echo.
    echo MySQL did not start. Open the XAMPP Control Panel and start MySQL there, then try again.
    pause
    exit /b 1
)
ping -n 2 127.0.0.1 >nul
goto waitmysql
:mysqlready

rem ---- One backup each day ---------------------------------------------------
rem Kept outside htdocs, so nobody can download it from the site.
rem The system also starts when the backup does not work.
set "today="
for /f "usebackq delims=" %%i in (`powershell -NoProfile -Command "Get-Date -Format yyyy-MM-dd"`) do set "today=%%i"
if not defined today goto backupdone
set "backup=%BACKUPS%\ceb_system_%today%.sql"
if exist "%backup%" goto backupdone
if not exist "%BACKUPS%" mkdir "%BACKUPS%"
echo Making today's backup...
"%XAMPP%\mysql\bin\mysqldump.exe" -u root --single-transaction --default-character-set=utf8mb4 --result-file="%backup%.part" ceb_system
if errorlevel 1 (
    echo The backup did not work. The system will still start.
    if exist "%backup%.part" del "%backup%.part"
    goto backupdone
)
move /y "%backup%.part" "%backup%" >nul
echo Saved: %backup%
:backupdone

rem ---- Apache ----------------------------------------------------------------
tasklist /fi "imagename eq httpd.exe" | find /i "httpd.exe" >nul
if errorlevel 1 (
    echo Starting Apache...
    start "Apache" /min /d "%XAMPP%" "%XAMPP%\apache\bin\httpd.exe"
)

set tries=0
:waitapache
curl.exe -s -f -o nul --max-time 5 http://localhost/ceb_system/login.php
if not errorlevel 1 goto apacheready
set /a tries+=1
if %tries% geq 15 (
    echo.
    echo The site did not open. Open the XAMPP Control Panel and start Apache there, then try again.
    pause
    exit /b 1
)
ping -n 2 127.0.0.1 >nul
goto waitapache
:apacheready

rem ---- Addresses -------------------------------------------------------------
set "ip="
for /f "usebackq delims=" %%i in (`powershell -NoProfile -Command "(Get-NetIPAddress -AddressFamily IPv4 | Where-Object { $_.PrefixOrigin -in 'Dhcp','Manual' -and $_.InterfaceAlias -notmatch 'Loopback|vEthernet' } | Select-Object -First 1).IPAddress"`) do set "ip=%%i"

echo.
echo CEB System is running.
echo   On this PC:                  http://localhost/ceb_system/
echo   From other PCs:              http://%COMPUTERNAME%/ceb_system/
if defined ip echo   From phones and other PCs:   http://%ip%/ceb_system/
echo.
echo You can close this window. The site stays on until this PC is turned off,
echo or until Apache and MySQL are stopped.
echo.
start "" http://localhost/ceb_system/
pause
