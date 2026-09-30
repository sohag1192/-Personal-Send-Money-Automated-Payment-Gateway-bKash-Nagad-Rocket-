@echo off
setlocal enabledelayedexpansion
title bKash ^& Nagad Payment Gateway Server (Port 8080)
color 0B

echo ===========================================================================
echo   Starting bKash ^& Nagad Payment Gateway Server...
echo ===========================================================================

:: Port configuration
set "PORT=8080"

:: 1. Detect PHP executable
set "PHP_BIN=php"
where php >nul 2>nul
if %errorlevel% neq 0 (
    if exist "C:\php\php.exe" (
        set "PHP_BIN=C:\php\php.exe"
    ) else if exist "C:\xampp\php\php.exe" (
        set "PHP_BIN=C:\xampp\php\php.exe"
    ) else if exist "C:\laragon\bin\php\php-8.4*\php.exe" (
        for /d %%d in (C:\laragon\bin\php\php-8.4*) do if exist "%%d\php.exe" set "PHP_BIN=%%d\php.exe"
    ) else if exist "C:\laragon\bin\php\php-8.2*\php.exe" (
        for /d %%d in (C:\laragon\bin\php\php-8.2*) do if exist "%%d\php.exe" set "PHP_BIN=%%d\php.exe"
    ) else if exist "C:\laragon\bin\php\php-8.1*\php.exe" (
        for /d %%d in (C:\laragon\bin\php\php-8.1*) do if exist "%%d\php.exe" set "PHP_BIN=%%d\php.exe"
    ) else if exist "C:\wamp64\bin\php\php8.*\php.exe" (
        for /d %%d in (C:\wamp64\bin\php\php8.*) do if exist "%%d\php.exe" set "PHP_BIN=%%d\php.exe"
    ) else (
        echo [ERROR] PHP executable was not found on your system!
        echo Please install PHP (or XAMPP / Laragon) and add it to your system PATH.
        echo.
        pause
        exit /b 1
    )
)

:: 2. Detect Local LAN/WiFi IP Address for Android App
set "LOCAL_IP=127.0.0.1"
for /f "tokens=2 delims=:" %%a in ('ipconfig ^| findstr /r /c:"IPv4 Address" /c:"IPv4.*: [0-9]"') do (
    for /f "tokens=1" %%b in ("%%a") do (
        if "%%b" neq "" if "%%b" neq "127.0.0.1" (
            set "LOCAL_IP=%%b"
        )
    )
)

:: 3. Set Working Directory to Project Root
cd /d "%~dp0"

echo.
echo ===========================================================================
echo       bKash ^& Nagad Personal Send Money Payment Gateway Server
echo ===========================================================================
echo.
echo   [*] Server Status:      RUNNING ON PORT !PORT!
echo   [*] Local Dashboard:    http://127.0.0.1:!PORT!/viewer.php
echo   [*] Login Page:         http://127.0.0.1:!PORT!/login.php
echo   [*] Default Login:      admin / admin123
echo.
echo   [*] LAN / WiFi IP:      http://!LOCAL_IP!:!PORT!
echo   [*] Android App API:    http://!LOCAL_IP!:!PORT!/bkash/index.php
echo   [*] Bearer Token:       BKASH_PERSONAL_2026_SECRET_KEY
echo.
echo   [*] Webhooks Portal:    http://127.0.0.1:!PORT!/webhooks.php
echo   [*] Live Event Stream:  http://127.0.0.1:!PORT!/webhook_stream.php
echo   [*] SMS Simulator:      http://127.0.0.1:!PORT!/test_simulator.php
echo.
echo ===========================================================================
echo   Press Ctrl+C anytime to stop the server.
echo ===========================================================================
echo.

:: 4. Automatically open dashboard in default browser after 1 second
start "" "http://127.0.0.1:!PORT!/viewer.php"

:: 5. Start Built-in PHP Server on 0.0.0.0:8080 with document root 'server'
"%PHP_BIN%" -S 0.0.0.0:!PORT! -t server
