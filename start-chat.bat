@echo off
cd /d "%~dp0"
start "" "http://127.0.0.1:8080"
echo.
echo Dari HP, buka http://[IPv4 di bawah ini]:8080
ipconfig | findstr /C:"IPv4"
echo.
php -d upload_max_filesize=20M -d post_max_size=22M -S 0.0.0.0:8080 -t public