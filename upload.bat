@echo off
REM ============================================
REM   GitHub Upload Script (Fixed & Safe)
REM   Author    : sohag1192
REM ============================================

cd /d "C:\Users\sohag\Documents\antigravity\optimistic-bardeen"

:: 1. Enable long paths in Git to prevent long file name crashes
git config core.longpaths true

:: 2. Auto-create .gitignore if it doesn't exist
IF NOT EXIST ".gitignore" (
    echo Creating standard .gitignore...
    (
        echo **/build/
        echo **/.gradle/
        echo **/.cxx/
        echo *.apk
        echo *.aab
        echo local.properties
        echo .idea/
        echo *.iml
        echo node_modules/
    ) > .gitignore
)

:: 3. Initialize Git if not present
IF NOT EXIST ".git" (
    echo Initializing new Git repository...
    git init
    git remote add origin https://github.com/sohag1192/-Personal-Send-Money-Automated-Payment-Gateway-bKash-Nagad-Rocket-.git
    git branch -M main
)

:: 4. Stage files
echo Staging files...
git add .
IF %ERRORLEVEL% NEQ 0 (
    echo.
    echo [ERROR] git add failed! Check for locked or corrupted build files.
    goto FAILED
)

:: 5. Commit changes
echo Committing changes...
set CURRDATE=%date% %time%
git commit -m "Auto commit on %CURRDATE% with Sohag1192 updates"

:: 6. Ensure branch is main
git branch -M main

:: 7. Push to GitHub
echo Pushing to GitHub...
git push -u origin main
IF %ERRORLEVEL% NEQ 0 (
    echo.
    echo [ERROR] git push failed!
    goto FAILED
)

echo.
echo ============================================
echo    Upload Completed Successfully to GitHub
echo ============================================
pause
exit /b 0

:FAILED
echo.
echo ============================================
echo    Upload FAILED! Please check errors above.
echo ============================================
pause
exit /b 1