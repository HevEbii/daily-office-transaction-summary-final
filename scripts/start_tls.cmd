@echo off
rem Starts the Week 14 Apache TLS front (XAMPP's httpd.exe with the project's own config).
rem Run from the project folder:   scripts\start_tls.cmd
rem Listens on https://localhost:8443 (API) and https://127.0.0.1:8444 (receiver). Stop with Ctrl-C.
rem Create the config first with:  bash scripts/setup_dev.sh
set "CONF=%~dp0..\backend\storage\tls\httpd-dots.conf"
if not exist "%CONF%" (
  echo backend\storage\tls\httpd-dots.conf is missing. Run: bash scripts/setup_dev.sh
  exit /b 1
)
"C:\xampp\apache\bin\httpd.exe" -f "%CONF%"
