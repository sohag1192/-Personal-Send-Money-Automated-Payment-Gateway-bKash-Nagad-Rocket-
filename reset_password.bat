@echo off
title Reset Admin Password - Payment Gateway
color 0E

echo ===========================================================================
echo       bKash ^& Nagad Payment Gateway - Emergency Password Reset
echo ===========================================================================
echo.

set /p USERNAME="Enter username to reset (default: admin): "
if "%USERNAME%"=="" set "USERNAME=admin"

set /p NEWPASS="Enter new password (default: admin123): "
if "%NEWPASS%"=="" set "NEWPASS=admin123"

echo.
echo Resetting password for user '%USERNAME%'...
php "%~dp0server\reset_password.php" %USERNAME% %NEWPASS%
echo.
pause
