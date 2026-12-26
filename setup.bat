@echo off
REM ==========================================================
REM QuickSite - Post-Clone Setup (Windows)
REM ==========================================================
REM
REM Run this after cloning, before your first page load.
REM
REM Usage:
REM   setup.bat                       (menu)
REM   setup.bat www.example.com       (pre-answer the public-folder rename,
REM                                    then show the menu)
REM   set PHP=C:\php83\php.exe        (then setup.bat: check that PHP's version
REM                                    rather than the php on the PATH; in
REM                                    PowerShell, $env:PHP = 'C:\php83\php.exe')
REM
REM A MENU, NOT A WALK. Every item is independent and re-runnable: come back
REM later to change one thing without answering the other five again. The
REM settings you choose are remembered in .quicksite.conf and read back the
REM next time you run this.
REM
REM   1. Public folder name   - match your vhost DocumentRoot (www, public_html)
REM   2. Secure folder name   - rename/nest the engine folder for obscurity
REM   3. URL space            - serve from a subdirectory (http://domain/web/)
REM   4. Environment          - production (default) or development
REM   5. Self-registration    - may visitors create their own accounts?
REM   6. Setup key            - read the first-run credential off disk
REM   7. Storage quotas       - per-account size and upload-rate ceilings
REM   8. Command console      - offer the raw command runner at /admin/command?
REM   9. Default language     - the language a new project starts in
REM  10. Idle sign-out        - how long the panel may go unused before it signs
REM                             you out
REM  11. Embed security page  - show the embed policy's page in the panel?
REM  12. nginx routes         - print the routes nginx needs, to paste into a
REM                             server block
REM  14. Preview addresses    - give each project's pages a host of their own,
REM                             apart from the panel's
REM
REM There is no 13 here: it is setup.sh's, the account PHP runs as on a Linux
REM server. The same number is the same item in both scripts.
REM
REM Items 1-3 rewrite init.php constants and the .htaccess routing. Items 4-5
REM and 7-11 write config files under the secure folder: items 5 and 10, and
REM item 7 for the storage ceiling, the account settings,
REM user\settings\accounts.php. Item 6 only reads, and item 12 only prints. Item 14 writes hosts.php, beside the files of items 7 to 9.
REM
REM Before anything else, it checks the PHP version: older than 8.3, it stops.
REM
REM It changes no file's owner. On a Linux server, setup.sh run as root gives the
REM account PHP runs as the data folders alone and keeps the code from it; on
REM Windows nothing separates the two (README, Linux servers).
REM
REM KNOWN LIMITS ON WINDOWS - what may not work, and when. One line per case;
REM a case met later is added here.
REM   - Answers piped in (type answers.txt | setup.bat): cmd's set /p keeps the
REM     first line only, and every later question reads nothing. Type them, or
REM     redirect a file: setup.bat < answers.txt
REM
REM WHAT THIS SCRIPT CANNOT DO: create your account. No account exists yet, so
REM there is nobody to be one. That happens in the browser at /admin/, and the
REM setup key (item 6) is what authorises it - see the notes there.
REM ==========================================================

setlocal enabledelayedexpansion

REM ==========================================================
REM The PHP floor - checked before anything is written
REM ==========================================================
REM QuickSite needs PHP 8.3 or later. This script asks the php on the PATH - or
REM the one the PHP variable names - for its version, and stops at once when it
REM is older, before any file below is written. Item 12 runs QuickSite's routes
REM generator with that same php, item 14 asks QuickSite's own rule about
REM hosts.php with it, and nothing else here runs PHP.
REM That is the command-line PHP: the web server's own may be a
REM separate install, which is why the README asks for a patched release of
REM the branch either way. Only the floor is checked here: patch numbers change
REM with every advisory, so they live in the README.
REM
REM -n runs it without php.ini, so an extension that fails to load prints
REM nothing here. The version is read with delayed expansion (!QS_PHP!), so a
REM path holding parentheses (Program Files (x86)) cannot close the for /f.
REM A version made of anything but digits is no version.
set "QS_PHP=%PHP%"
if not defined QS_PHP for /f "delims=" %%p in ('where php 2^>nul') do if not defined QS_PHP set "QS_PHP=%%p"
set "QS_PHP_ID="
set "QS_PHP_VER="
if defined QS_PHP for /f "tokens=1,2" %%a in ('call "!QS_PHP!" -n -r "echo PHP_VERSION_ID, ' ', PHP_VERSION;" 2^>nul') do if not defined QS_PHP_ID (
    set "QS_PHP_ID=%%a"
    set "QS_PHP_VER=%%b"
)
if defined QS_PHP_ID for /f "delims=0123456789" %%x in ("!QS_PHP_ID!") do set "QS_PHP_ID="
if not defined QS_PHP_ID (
    echo.
    if defined QS_PHP (
        echo   ^^! The PHP version could not be checked: !QS_PHP! answered no version.
        echo     QuickSite needs PHP 8.3 or later.
    ) else (
        echo   ^^! The PHP version could not be checked: no php command was found.
        echo     QuickSite needs PHP 8.3 or later. To have it checked, name one before setup.bat:
        echo       Command Prompt:  set PHP=C:\path\to\php.exe
        echo       PowerShell:      $env:PHP = 'C:\path\to\php.exe'
    )
) else if !QS_PHP_ID! LSS 80300 (
    echo.
    echo   X QuickSite needs PHP 8.3 or later; the PHP found here ^(!QS_PHP!, !QS_PHP_VER!^) is older.
    echo     Install a supported PHP, a patched release of its branch ^(see the README^), and run setup again.
    echo.
    set "QS_ANYKEY="
    set /p "QS_ANYKEY=  Press Enter to close... "
    exit /b 1
)

set "SCRIPT_DIR=%~dp0"
set "PUBLIC_DIR=%SCRIPT_DIR%public"
set "SECURE_DIR=%SCRIPT_DIR%secure"
set "PUBLIC_FOLDER_NAME=public"
set "SECURE_FOLDER_NAME=secure"
set "PUBLIC_SPACE="

REM Read existing config if available (re-run detection)
set "CONF_FILE=%SCRIPT_DIR%.quicksite.conf"
REM Has setup ever run here? Captured BEFORE save_conf writes the file, because
REM the landing-page drop below is a first-launch-only action.
set "FIRST_LAUNCH=yes"
if exist "%CONF_FILE%" set "FIRST_LAUNCH=no"
if exist "%CONF_FILE%" (
    for /f "usebackq tokens=1,2 delims==" %%a in ("%CONF_FILE%") do (
        if "%%a"=="PUBLIC_FOLDER_NAME" set "PUBLIC_FOLDER_NAME=%%b"
        if "%%a"=="SECURE_FOLDER_NAME" set "SECURE_FOLDER_NAME=%%b"
        if "%%a"=="PUBLIC_SPACE" set "PUBLIC_SPACE=%%b"
    )
    set "PUBLIC_DIR=!SCRIPT_DIR!!PUBLIC_FOLDER_NAME!"
    set "SECURE_DIR=!SCRIPT_DIR!!SECURE_FOLDER_NAME!"
)

REM ---- Crash recovery: locate folders renamed without us -------------------
if not exist "!PUBLIC_DIR!" (
    for /d %%d in ("%SCRIPT_DIR%*") do (
        if exist "%%d\init.php" (
            set "PUBLIC_FOLDER_NAME=%%~nxd"
            set "PUBLIC_DIR=!SCRIPT_DIR!%%~nxd"
        )
    )
)
if not exist "!SECURE_DIR!" (
    if exist "!PUBLIC_DIR!\init.php" (
        for /f "tokens=2 delims='" %%a in ('findstr /c:"SECURE_FOLDER_NAME" "!PUBLIC_DIR!\init.php" 2^>nul') do (
            if exist "%SCRIPT_DIR%%%a" (
                set "SECURE_DIR=%SCRIPT_DIR%%%a"
                set "SECURE_FOLDER_NAME=%%a"
            )
        )
    )
)

echo.
echo ========================================
echo        QuickSite Setup (Windows)
echo ========================================

call :maybe_place_landing_page
call :maybe_create_embed_policy
call :save_conf

REM A public folder name given on the command line pre-answers item 1.
if not "%~1"=="" (
    set "ARG_PUBLIC=%~1"
    call :item_public
    call :save_conf
)

REM ==========================================================
REM The menu
REM ==========================================================
:menu
call :read_state
call :hosts_read
echo.
echo   Public folder:      !PUBLIC_FOLDER_NAME!
echo   Secure folder:      !SECURE_FOLDER_NAME!
echo   URL space:          !SPACE_LABEL!
echo   Environment:        !ENV_LABEL!
echo   Self-registration:  !SELFREG_LABEL!
echo   Storage quotas:     !QUOTA_LABEL!
echo   Command console:    !CONSOLE_LABEL!
echo   Default language:   !DEFLANG_LABEL!
echo   Idle sign-out:      !IDLE_LABEL!
echo   Embed security:     !EMBED_LABEL!
echo   Preview addresses:  !HOSTS_LABEL!
echo.
echo     1^) Rename the public folder
echo     2^) Rename the secure folder
echo     3^) Change the URL space / prefix
echo     4^) Switch environment (development / production)
echo     5^) Turn self-registration on / off
echo     6^) Show my setup key
echo     7^) Storage quotas (per user)
echo     8^) Offer / withhold the command console ^(/admin/command^)
echo     9^) Default language for new projects
echo    10^) Idle sign-out ^(how long the panel may go unused^)
echo    11^) Show / hide the Embed Security page ^(/admin/embed-security^)
echo    12^) Print the nginx routes ^(to paste into a server block^)
echo    14^) Preview addresses ^(a host of their own for each project's pages^)
echo     q^) Finish
echo.
set "CHOICE="
set /p "CHOICE=  Choice: "

if "!CHOICE!"=="1" goto :go_public
if "!CHOICE!"=="2" goto :go_secure
if "!CHOICE!"=="3" goto :go_space
if "!CHOICE!"=="4" goto :go_env
if "!CHOICE!"=="5" goto :go_selfreg
if "!CHOICE!"=="6" goto :go_token
if "!CHOICE!"=="7" goto :go_quota
if "!CHOICE!"=="8" goto :go_console
if "!CHOICE!"=="9" goto :go_deflang
if "!CHOICE!"=="10" goto :go_idle
if "!CHOICE!"=="11" goto :go_embed
if "!CHOICE!"=="12" goto :go_nginx
if "!CHOICE!"=="13" goto :go_account
if "!CHOICE!"=="14" goto :go_hosts
if /i "!CHOICE!"=="q" goto :finish
if "!CHOICE!"=="" goto :finish
echo   Unknown choice: !CHOICE!
goto :menu

:go_public
set "ARG_PUBLIC="
call :item_public
call :save_conf
call :pause_menu
goto :menu

:go_secure
call :item_secure
call :save_conf
call :pause_menu
goto :menu

:go_space
call :item_space
call :save_conf
call :pause_menu
goto :menu

:go_env
call :item_environment
call :pause_menu
goto :menu

:go_selfreg
call :item_selfreg
call :pause_menu
goto :menu

:go_token
call :item_token
call :pause_menu
goto :menu

:go_quota
call :item_quota
call :pause_menu
goto :menu

:go_console
call :item_console
call :pause_menu
goto :menu

:go_deflang
call :item_deflang
call :pause_menu
goto :menu

:go_idle
call :item_idle
call :pause_menu
goto :menu

:go_embed
call :item_embed
call :pause_menu
goto :menu

:go_nginx
call :item_nginx
call :pause_menu
goto :menu

:go_account
echo   13 names the account PHP runs as: it is setup.sh's, on Linux. Nothing to do here.
goto :menu

:go_hosts
call :item_hosts
call :pause_menu
goto :menu

REM ==========================================================
REM Finish
REM ==========================================================
:finish
call :save_conf
call :read_state
call :hosts_read
echo.
echo ========================================
echo   Setup complete
echo ========================================
echo.
echo   Public folder:      !PUBLIC_FOLDER_NAME!
echo   Secure folder:      !SECURE_FOLDER_NAME!
echo   URL space:          !SPACE_LABEL!
echo   Environment:        !ENV_LABEL!
echo   Self-registration:  !SELFREG_LABEL!
echo   Storage quotas:     !QUOTA_LABEL!
echo   Command console:    !CONSOLE_LABEL!
echo   Default language:   !DEFLANG_LABEL!
echo   Idle sign-out:      !IDLE_LABEL!
echo   Embed security:     !EMBED_LABEL!
echo   Preview addresses:  !HOSTS_LABEL!
echo.
echo   Next steps:
echo     1. Point your vhost DocumentRoot at the public folder
echo     2. Restart your web server
echo     3. On nginx: choose item 12 and paste the routes it prints, with the
echo        block it names, into your server block. On Apache: nothing to do.
echo     4. Load http://your-domain/admin/ once - this writes your setup key.
echo        On nginx that page first checks the routes from your browser, and
echo        says which one is missing.
echo     5. Run setup.bat again and choose item 6 to read your setup key,
echo        then create your first account on the /admin/ page.
echo.
echo   That account starts with no project: New Project, on the Dashboard, makes
echo   a blank one or a whole site from a template.
echo.
pause
goto :eof

REM ==========================================================
REM State readers - the menu shows what is actually on disk
REM ==========================================================
REM ==========================================================
REM Item 7 - storage quotas
REM ==========================================================
REM The two limits stand in two files: the storage ceiling is the shipped user
REM interface's (storage_bytes in accounts.php, as items 5 and 10 write theirs),
REM the upload rate is quota.php's. Each is asked for alone: Enter keeps what is
REM there, 0 is no limit.
REM
REM Absent means THE DEFAULTS, and that is a real setting rather than a missing
REM one: a fresh install has neither key nor quota.php and must not refuse uploads
REM out of the box, so choosing no limit where none is set writes nothing.
:item_quota
call :read_state
echo.
echo   Storage quotas
echo.
echo   Limits applied per ACCOUNT, on two independent axes. Any signed-in
echo   user can otherwise upload until the disk is full.
echo.
echo     total bytes   the combined size of everything the account owns.
echo                   Refused with 507 before the write, not after.
echo     upload rate   how many uploads it may perform per period. Bounds
echo                   churn (upload, delete, repeat) rather than volume.
echo.
echo   Currently: !QUOTA_LABEL!
echo.
echo   The size caps and the write rate apply whatever you answer. The total is
echo   written in user\settings\accounts.php, the upload rate in quota.php, each
echo   documented in its .example, which is never modified.
echo.
if defined OWN_USERS (
    echo   Of the total alone:
    call :say_own_users
)

set "Q_MB="
set /p "Q_MB=  Max total size per user, in MB [Enter = keep, 0 = unlimited]: "
set "Q_UP="
set /p "Q_UP=  Max uploads per period       [Enter = keep, 0 = unlimited]: "

REM Reject non-numeric input rather than coercing it: "2GB" would otherwise
REM become 0, i.e. unlimited, which is the opposite of what was asked for. Nine
REM digits at most: never more than PHP counts in one integer. Leading zeros go,
REM or PHP would read the number as octal.
set "Q_NUM=!Q_MB!"
call :quota_number
if "!Q_OK!"=="0" (
    echo   X Not a whole number of MB: !Q_MB!
    goto :eof
)
set "Q_MB=!Q_NUM!"
set "Q_NUM=!Q_UP!"
call :quota_number
if "!Q_OK!"=="0" (
    echo   X Not a whole number: !Q_UP!
    goto :eof
)
set "Q_UP=!Q_NUM!"

set "Q_HOURS="
set "Q_PERIOD="
if "!Q_UP!"=="" goto :quota_asked
if "!Q_UP!"=="0" goto :quota_asked
set /p "Q_HOURS=  ...per how many hours [1]: "
if "!Q_HOURS!"=="" set "Q_HOURS=1"
set "Q_NUM=!Q_HOURS!"
call :quota_number
if not "!Q_NUM:~5!"=="" set "Q_OK=0"
if "!Q_NUM!"=="0" set "Q_OK=0"
if "!Q_OK!"=="0" (
    echo   X Not a whole number of hours: !Q_HOURS!
    goto :eof
)
set /a Q_PERIOD=Q_NUM * 3600
:quota_asked
echo.
if "!Q_MB!!Q_UP!"=="" echo   Unchanged.

REM The storage ceiling, in accounts.php, written as a number of MB: cmd's own
REM arithmetic stops at 2 GB. No limit where none is set needs no line.
if "!Q_MB!"=="" goto :quota_uploads
if "!Q_MB!"=="0" if not defined STORAGE_SET (
    echo   + No storage ceiling, which is what a fresh install has.
    goto :quota_uploads
)
set "SW_KEY=storage_bytes"
set "SW_VALUE=!Q_MB! * 1024 * 1024"
if "!Q_MB!"=="0" set "SW_VALUE=0"
set "Q_WANTED=!SW_VALUE: =!"
call :setting_write
call :read_state
if not "!STORAGE_SET!"=="!Q_WANTED!" (
    echo   X Could not set the value automatically.
    echo     Edit this file by hand and set 'storage_bytes' =^> !SW_VALUE!:
    echo     !SETTINGS_FILE!
    goto :quota_uploads
)
if "!Q_MB!"=="0" (
    echo   + No storage ceiling, written to user\settings\accounts.php
) else (
    echo   + Storage ceiling: !Q_MB! MB per user, written to user\settings\accounts.php
)

REM The upload rate, in quota.php. No limit where there is no such file needs none.
:quota_uploads
if "!Q_UP!"=="" goto :quota_done
if "!Q_UP!"=="0" if not exist "!QUOTA_FILE!" (
    echo   + No upload rate: quota.php left absent, which is what a fresh install has.
    goto :quota_done
)

REM quota.php.example is the shipped documentation and is never edited: the
REM live file is a COPY with the numbers patched, so every explanatory comment
REM survives into the file the deployer will actually read later.
if not exist "!QUOTA_FILE!" (
    if not exist "!CONFIG_DIR!\quota.php.example" (
        echo   X Error: quota.php.example is missing
        goto :eof
    )
    copy /y "!CONFIG_DIR!\quota.php.example" "!QUOTA_FILE!" >nul
)

set "PS_Q_TEMP=%TEMP%\qs_setup_quota.ps1"
echo $f = '!QUOTA_FILE!' > "%PS_Q_TEMP%"
echo $u = '!Q_UP!' >> "%PS_Q_TEMP%"
echo $p = '!Q_PERIOD!' >> "%PS_Q_TEMP%"
echo $c = Get-Content $f -Raw -Encoding UTF8 >> "%PS_Q_TEMP%"
REM Anchored per-line so the COMMENTED example value above each setting (those
REM lines begin with //) is left alone. The '>' characters sit inside double
REM quotes, which is what stops cmd reading them as redirects - no caret.
REM No exclamation mark on either: with one, cmd would drop the ^ of the pattern.
echo $c = $c -replace "(?m)^([ \t]*)'max_uploads'\s*=>.*", ('${1}' + "'max_uploads'    => " + $u + ",") >> "%PS_Q_TEMP%"
if defined Q_HOURS echo $c = $c -replace "(?m)^([ \t]*)'period_seconds'\s*=>.*", ('${1}' + "'period_seconds' => " + $p + ",") >> "%PS_Q_TEMP%"
echo [IO.File]::WriteAllText($f, $c, (New-Object System.Text.UTF8Encoding $false)) >> "%PS_Q_TEMP%"
powershell -NoProfile -ExecutionPolicy Bypass -File "%PS_Q_TEMP%" >nul 2>&1

del "%PS_Q_TEMP%" 2>nul
echo   + Upload rate written to quota.php

:quota_done
call :read_state
echo     !QUOTA_LABEL!
if defined QUOTA_MOVED (
    echo   Note: quota.php still holds max_total_bytes. Nothing reads it any more: the
    echo     ceiling is the one above. Take that line out of quota.php:
    echo     !QUOTA_FILE!
)
goto :eof

REM Said by an item that writes a setting of accounts.php, when the deployer's own
REM user interface answers in the shipped one's place (OWN_USERS).
:say_own_users
if not defined OWN_USERS goto :eof
echo   Note: a user interface of your own is in place ^(user\implementation.php^). This
echo     setting is the shipped one's: it counts only if yours reads accounts.php.
echo.
goto :eof

REM Q_OK=1 when Q_NUM is empty or a whole number of nine digits at most, whose
REM leading zeros go; 0 otherwise.
:quota_number
set "Q_OK=1"
if not defined Q_NUM goto :eof
for /f "delims=0123456789" %%A in ("!Q_NUM!") do set "Q_OK=0"
if not "!Q_NUM:~9!"=="" set "Q_OK=0"
if "!Q_OK!"=="0" goto :eof
:quota_number_strip
if "!Q_NUM:~0,1!"=="0" if not "!Q_NUM!"=="0" (
    set "Q_NUM=!Q_NUM:~1!"
    goto :quota_number_strip
)
goto :eof

:read_state
set "CONFIG_DIR=!SECURE_DIR!\management\config"
set "ENV_FILE=!CONFIG_DIR!\environment.php"
REM The account settings (items 5 and 10). The deployer's accounts.php returns
REM only the keys it changes; every other key keeps the value of the shipped
REM accounts.php.example, which is never edited.
set "SETTINGS_FILE=!SECURE_DIR!\user\settings\accounts.php"
set "SETTINGS_SHIPPED=!SECURE_DIR!\user-examples\settings\accounts.php.example"
set "KEY_FILE=!SECURE_DIR!\data\user-examples\setup-key.txt"
REM Set while the deployer's own user interface answers in the shipped one's place, as
REM the engine finds it: the settings of accounts.php are the shipped one's.
set "OWN_USERS="
if exist "!SECURE_DIR!\user\implementation.php" set "OWN_USERS=1"
set "ACCOUNTS_FILE=!SECURE_DIR!\data\user-examples\accounts.json"

if "!PUBLIC_SPACE!"=="" (
    set "SPACE_LABEL=(none) - served from the domain root"
) else (
    REM No caret before the '>' here: inside set "..." the quotes already stop
    REM cmd reading it as a redirect, and an escape it does not need survives
    REM into the value as a literal '^'.
    set "SPACE_LABEL=!PUBLIC_SPACE!  -> http://your-domain/!PUBLIC_SPACE!/"
)

set "ENV_LABEL=production  (default - no environment.php yet)"
if exist "!ENV_FILE!" (
    set "ENV_LABEL=production  (value unreadable - check environment.php)"
    findstr /c:"'environment' => 'production'" "!ENV_FILE!" >nul 2>&1 && set "ENV_LABEL=production"
    findstr /c:"'environment' => 'development'" "!ENV_FILE!" >nul 2>&1 && set "ENV_LABEL=development  (may call localhost / LAN addresses)"
)

set "QUOTA_FILE=!CONFIG_DIR!\quota.php"
call :quota_read

call :selfreg_read

REM ABSENT MEANS ALLOWED here. The console writes nothing and grants nothing:
REM every command it lists is already reachable at /management/ by any caller
REM whose role allows it. So a fresh install nobody configured keeps its
REM developer tooling.
REM
REM Note the "value unreadable" branch says OFF, not the default. Absent and
REM broken are opposite answers here, and a broken console.php leaves the console
REM off - the only reason to create the file is to turn it off, so a typo must
REM not silently re-open it. The engine reads it the same way.
set "CONSOLE_FILE=!CONFIG_DIR!\console.php"
set "CONSOLE_LABEL=on   (default - console.php not created yet)"
if exist "!CONSOLE_FILE!" (
    set "CONSOLE_LABEL=off  (value unreadable - check console.php)"
    findstr /c:"    'allow_console' => false," "!CONSOLE_FILE!" >nul 2>&1 && set "CONSOLE_LABEL=off  (/admin/command is not offered)"
    findstr /c:"    'allow_console' => true," "!CONSOLE_FILE!" >nul 2>&1 && set "CONSOLE_LABEL=on"
)

REM ABSENT MEANS SHOWN for the Embed Security page too, and a broken file hides
REM it, for the console's reason: the file exists only to say no.
set "EMBED_FILE=!CONFIG_DIR!\embed-security.php"
set "EMBED_LABEL=shown  (default - embed-security.php not created yet)"
if exist "!EMBED_FILE!" (
    set "EMBED_LABEL=hidden  (value unreadable - check embed-security.php)"
    findstr /c:"    'show_embed_security' => false," "!EMBED_FILE!" >nul 2>&1 && set "EMBED_LABEL=hidden  (/admin/embed-security is not in the menu)"
    findstr /c:"    'show_embed_security' => true," "!EMBED_FILE!" >nul 2>&1 && set "EMBED_LABEL=shown"
)

REM The default language for new projects. ABSENT MEANS 'en', and so does a
REM file the engine cannot use - broken, or naming a code the language list
REM does not hold. The label says which of the two, because a file somebody
REM wrote that the engine ignores is worth a look (the engine logs why).
REM The list is the installation's own languages.json when it has made one,
REM the shipped list otherwise. (The engine also falls back to the shipped list
REM when the own copy is not JSON; findstr cannot tell, so that is the one case
REM where the two disagree.)
set "DEFLANG_FILE=!CONFIG_DIR!\default-language.php"
set "LANGLIST_FILE=!CONFIG_DIR!\languages.json.example"
if exist "!CONFIG_DIR!\languages.json" set "LANGLIST_FILE=!CONFIG_DIR!\languages.json"
set "DEFLANG_EFFECTIVE=en"
set "DEFLANG_LABEL=en   (default - default-language.php not created yet)"
if exist "!DEFLANG_FILE!" call :deflang_read

REM The idle sign-out: accounts.php's session_idle_minutes, in minutes. ABSENT
REM MEANS THE SHIPPED VALUE, 1 day.
call :idle_read
goto :eof

REM The code default-language.php names, when it is one the list holds. The
REM pattern writes the quotes around the key as '.', so no single quote reaches
REM the for /f command line, and it is anchored at the start of the line so the
REM file's own comments - which talk about the setting - never match.
:deflang_read
set "DEFLANG_LABEL=en   (value unusable - check default-language.php)"
set "DL_CODE="
for /f "tokens=4 delims='" %%a in ('findstr /r /c:"^ *.default_language. *=> *.[a-z]*.," "!DEFLANG_FILE!" 2^>nul') do if not defined DL_CODE set "DL_CODE=%%a"
if not defined DL_CODE goto :eof
call :deflang_listed
if errorlevel 1 goto :eof
set "DEFLANG_LABEL=!DL_CODE!"
set "DEFLANG_EFFECTIVE=!DL_CODE!"
goto :eof

REM errorlevel 0 when DL_CODE is a code in the language list: two or three
REM lowercase letters (the engine's own rule, spelled letter by letter because
REM findstr's [a-z] also matches most capitals), then a key of the list. The
REM value is passed in a variable, never as a call argument: call parses its
REM arguments a second time, and an & typed at the prompt would run.
:deflang_listed
set "DL_TMP=%TEMP%\qs_setup_deflang.txt"
> "!DL_TMP!" echo(!DL_CODE!
findstr /r /x /c:"[abcdefghijklmnopqrstuvwxyz][abcdefghijklmnopqrstuvwxyz]" /c:"[abcdefghijklmnopqrstuvwxyz][abcdefghijklmnopqrstuvwxyz][abcdefghijklmnopqrstuvwxyz]" "!DL_TMP!" >nul 2>&1
set "DL_SHAPE=!errorlevel!"
del "!DL_TMP!" 2>nul
if not "!DL_SHAPE!"=="0" exit /b 1
if not exist "!LANGLIST_FILE!" exit /b 1
findstr /r /c:"\"!DL_CODE!\" *:" "!LANGLIST_FILE!" >nul 2>&1
if errorlevel 1 exit /b 1
exit /b 0

REM SI_VALUE: the value on key SI_KEY's own line in file SI_FILE - optional
REM spaces, the quoted key, =>, the value, a comma - or empty when the file or
REM the line is absent. /b anchors it at the start of the line, so a
REM commented-out line never counts; the quotes around the key are written '.'
REM so no single quote reaches the for /f command line, as deflang_read does.
:setting_in
set "SI_VALUE="
if not exist "!SI_FILE!" goto :eof
for /f "tokens=2 delims=>," %%a in ('findstr /b /r /c:" *.!SI_KEY!. *=>.*," "!SI_FILE!" 2^>nul') do if not defined SI_VALUE set "SI_VALUE=%%a"
if defined SI_VALUE set "SI_VALUE=!SI_VALUE: =!"
goto :eof

REM The two limits of item 7. STORAGE_SET: the ceiling the deployer's accounts.php
REM sets, its spaces taken out, or empty, and the shipped one applies then; this
REM script writes it as a number of MB, 500 * 1024 * 1024. QUOTA_MOVED: set while
REM quota.php holds a ceiling of its own, which nothing reads any more.
:quota_read
set "SI_KEY=storage_bytes"
set "SI_FILE=!SETTINGS_FILE!"
call :setting_in
set "STORAGE_SET=!SI_VALUE!"
set "QL_PARTS="
if not defined SI_VALUE (
    set "SI_FILE=!SETTINGS_SHIPPED!"
    call :setting_in
)
set "QL_BYTES=!SI_VALUE!"
if defined QL_BYTES if not "!QL_BYTES!"=="0" (
    set "QL_PARTS=a storage ceiling"
    for /f "tokens=1-4 delims=*" %%a in ("!QL_BYTES!") do if "%%b%%c%%d"=="10241024" set "QL_PARTS=%%a MB per user"
)
set "QL_UP="
set "QUOTA_MOVED="
if exist "!QUOTA_FILE!" (
    set "SI_FILE=!QUOTA_FILE!"
    set "SI_KEY=max_uploads"
    call :setting_in
    if defined SI_VALUE if not "!SI_VALUE!"=="0" set "QL_UP=!SI_VALUE! uploads per period"
    set "SI_KEY=max_total_bytes"
    call :setting_in
    if defined SI_VALUE if not "!SI_VALUE!"=="0" set "QUOTA_MOVED=1"
)
if defined QL_PARTS if defined QL_UP set "QL_PARTS=!QL_PARTS!, "
set "QL_PARTS=!QL_PARTS!!QL_UP!"
if defined QL_PARTS (
    set "QUOTA_LABEL=!QL_PARTS!  (the size caps and the write rate apply too)"
) else (
    set "QUOTA_LABEL=no storage ceiling, no upload rate  (the size caps and the write rate apply)"
)
if defined OWN_USERS set "QUOTA_LABEL=!QUOTA_LABEL!  (the storage is your own user interface's to say)"
if defined QUOTA_MOVED set "QUOTA_LABEL=!QUOTA_LABEL!  (quota.php still holds max_total_bytes, which limits nobody: item 7)"
goto :eof

REM Self-registration as it applies: the deployer's line when it has one, the
REM shipped file's line otherwise, off when neither file sets it.
:selfreg_read
set "SI_KEY=register"
set "SI_FILE=!SETTINGS_FILE!"
call :setting_in
set "SR_SRC="
if not defined SI_VALUE (
    set "SR_SRC=default - accounts.php does not set it"
    set "SI_FILE=!SETTINGS_SHIPPED!"
    call :setting_in
)
if not defined SI_VALUE set "SI_VALUE=false"
set "SELFREG_LABEL=?    (value unreadable - check accounts.php)"
if /i "!SI_VALUE!"=="false" (
    if defined SR_SRC (set "SELFREG_LABEL=off  (!SR_SRC!)") else (set "SELFREG_LABEL=off")
)
if /i "!SI_VALUE!"=="true" (
    if defined SR_SRC (set "SELFREG_LABEL=on   (!SR_SRC!; anyone may create an account at /admin/register)") else (set "SELFREG_LABEL=on   (anyone may create an account at /admin/register)")
)
goto :eof

REM The idle sign-out. IDLE_SET: what the deployer's accounts.php sets, as
REM written, or empty. IDLE_EFFECTIVE: what applies, in minutes - the
REM deployer's value, the shipped one without it, 1 day when neither file sets
REM one. The label tells "accounts.php sets it" from "the shipped value
REM applies", and says when a value is one the engine refuses: a number of
REM minutes outside 5 to 43200 stops QuickSite until it is fixed.
:idle_read
set "SI_KEY=session_idle_minutes"
set "SI_FILE=!SETTINGS_FILE!"
call :setting_in
set "IDLE_SET=!SI_VALUE!"
set "IV_VALUE=!IDLE_SET!"
if not defined IV_VALUE (
    set "SI_FILE=!SETTINGS_SHIPPED!"
    call :setting_in
    set "IV_VALUE=!SI_VALUE!"
)
call :idle_in_range
set "IDLE_EFFECTIVE=1440"
if "!IV_OK!"=="1" set "IDLE_EFFECTIVE=!IV_NUM!"
set /a IW_SECS=IDLE_EFFECTIVE * 60
call :idle_words
if not defined IDLE_SET (
    set "IDLE_LABEL=!IDLE_WORDS!  (default - accounts.php does not set it)"
    goto :eof
)
if not "!IV_OK!"=="1" (
    set "IDLE_LABEL=?  (accounts.php says !IDLE_SET!; the engine accepts 5 to 43200 minutes - check accounts.php)"
    goto :eof
)
set "IDLE_LABEL=!IDLE_WORDS!"
goto :eof

REM IV_OK=1 when IV_VALUE is a whole number of minutes the engine accepts, 5 to
REM 43200 (30 days), with IV_NUM that number without leading zeros (which set /a
REM and if would read as octal).
:idle_in_range
set "IV_OK=0"
set "IV_NUM=!IV_VALUE!"
if not defined IV_NUM goto :eof
for /f "delims=0123456789" %%x in ("!IV_NUM!") do goto :eof
if not "!IV_NUM:~5!"=="" goto :eof
:idle_in_range_strip
if "!IV_NUM:~0,1!"=="0" if not "!IV_NUM!"=="0" (
    set "IV_NUM=!IV_NUM:~1!"
    goto :idle_in_range_strip
)
if !IV_NUM! LSS 5 goto :eof
if !IV_NUM! GTR 43200 goto :eof
set "IV_OK=1"
goto :eof

REM Sets key SW_KEY to the PHP value SW_VALUE in the deployer's accounts.php:
REM replaces the key's line when the file has one, or inserts it just before
REM the closing ];. No other line changes. The folders and the file are created
REM when missing. The caller reads the value back to know it worked. Every
REM '<' and '>' below sits inside double quotes, which is what stops cmd
REM reading it as a redirect.
:setting_write
if not exist "!SECURE_DIR!\user\settings" mkdir "!SECURE_DIR!\user\settings" 2>nul
set "PS_SET_TEMP=%TEMP%\qs_setup_settings.ps1"
echo $f = '!SETTINGS_FILE!' > "%PS_SET_TEMP%"
echo $k = '!SW_KEY!' >> "%PS_SET_TEMP%"
echo $v = '!SW_VALUE!' >> "%PS_SET_TEMP%"
echo $u = New-Object System.Text.UTF8Encoding $false >> "%PS_SET_TEMP%"
echo $t = "<?php`n// The settings of the accounts and sessions this installation changes. Each key here replaces the shipped value`n// (<secure>/user-examples/settings/accounts.php.example); a key left out keeps it.`nreturn [`n];`n" >> "%PS_SET_TEMP%"
echo if (Test-Path -LiteralPath $f) { $t = [IO.File]::ReadAllText($f, $u) } >> "%PS_SET_TEMP%"
echo if ($t.EndsWith("`n")) { $t = $t.Substring(0, $t.Length - 1) } >> "%PS_SET_TEMP%"
echo $a = [Collections.Generic.List[string]]($t -split "`n") >> "%PS_SET_TEMP%"
echo $line = "    '" + $k + "' => " + $v + "," >> "%PS_SET_TEMP%"
echo $pat = "^\s*'" + $k + "'\s*=>\s*[^,]*[^,\s]\s*," >> "%PS_SET_TEMP%"
echo $hit = $false; $at = -1 >> "%PS_SET_TEMP%"
echo for ($i = 0; $i -lt $a.Count; $i++) { if ($a[$i] -cmatch $pat) { $a[$i] = $line; $hit = $true } elseif ($a[$i] -match "^\s*\];\s*$") { $at = $i } } >> "%PS_SET_TEMP%"
echo if (-not $hit) { if ($at -lt 0) { exit 3 }; $a.Insert($at, $line) } >> "%PS_SET_TEMP%"
echo [IO.File]::WriteAllText($f, (($a -join "`n") + "`n"), $u) >> "%PS_SET_TEMP%"
powershell -NoProfile -ExecutionPolicy Bypass -File "%PS_SET_TEMP%" <nul >nul 2>&1
del "%PS_SET_TEMP%" 2>nul
goto :eof

REM IDLE_WORDS: IW_SECS seconds in the largest unit that holds them whole - 86400
REM is "1 day", 5400 is "90 minutes": the setting as it is, never rounded.
:idle_words
set "IW_U=second"
set "IW_N=!IW_SECS!"
set /a IW_R=IW_SECS %% 60
if not "!IW_R!"=="0" goto :idle_words_say
set /a IW_N=IW_SECS / 60
set "IW_U=minute"
set /a IW_R=IW_SECS %% 3600
if not "!IW_R!"=="0" goto :idle_words_say
set /a IW_N=IW_SECS / 3600
set "IW_U=hour"
set /a IW_R=IW_SECS %% 86400
if not "!IW_R!"=="0" goto :idle_words_say
set /a IW_N=IW_SECS / 86400
set "IW_U=day"
:idle_words_say
if "!IW_N!"=="1" (set "IDLE_WORDS=1 !IW_U!") else (set "IDLE_WORDS=!IW_N! !IW_U!s")
goto :eof

REM A line-oriented "press Enter", not `pause`. `pause` consumes a single
REM CHARACTER, so on a redirected stdin it splits a line in half and the menu
REM then reads the remainder as a bogus choice. set /p consumes a whole line,
REM which behaves identically for a person and correctly for a script.
:pause_menu
echo.
set "QS_ANYKEY="
set /p "QS_ANYKEY=  Press Enter to return to the menu... "
goto :eof

:save_conf
(
    echo PUBLIC_FOLDER_NAME=!PUBLIC_FOLDER_NAME!
    echo SECURE_FOLDER_NAME=!SECURE_FOLDER_NAME!
    echo PUBLIC_SPACE=!PUBLIC_SPACE!
) > "%CONF_FILE%"
goto :eof

REM ==========================================================
REM Item 12 - the nginx routes, printed
REM ==========================================================
REM nginx reads no .htaccess file: its routes are location blocks, written by ONE
REM generator, QuickSite's own (generate_nginx_config, NginxConfig.php in the
REM secure folder). This item runs it with the php checked above and prints what
REM it writes, to paste inside a server block. It writes nothing and reloads
REM nothing: on a Linux server, setup.sh run as root installs the routes in a
REM file only root writes, outside the QuickSite folder, and reloads nginx.
REM
REM The size is checked by the generator itself, which refuses one nginx could
REM not read. No exclamation mark in the PHP below: delayed expansion would eat it.
:item_nginx
echo.
echo nginx routes
echo.
echo   nginx reads no .htaccess file, so QuickSite's routes are given to it as
echo   location blocks. This prints them, to paste inside your server { } block.
echo   An Apache server needs none of this.
echo.
if not defined QS_PHP (
    echo   X No php command was found, and the routes are written by QuickSite's own
    echo     generator. Name one before setup.bat:
    echo       Command Prompt:  set PHP=C:\path\to\php.exe
    echo       PowerShell:      $env:PHP = 'C:\path\to\php.exe'
    goto :eof
)
if not exist "!SECURE_DIR!\src\functions\NginxConfig.php" (
    echo   X The routes generator is not where it belongs:
    echo     !SECURE_DIR!\src\functions\NginxConfig.php
    goto :eof
)
echo   nginx refuses a request body above its own limit before PHP runs, and its
echo   default is 1 MB. The limit belongs one megabyte above the post_max_size of
echo   the PHP that SERVES the site. The panel's routes page shows that figure
echo   (/admin/ on nginx, signed out). Leave the answer empty to take the figure
echo   of the php on this command line, which may read another php.ini.
echo.
set "NGINX_SIZE="
set /p "NGINX_SIZE=  Largest request body, as nginx writes it (51m), or Enter: "
echo.
echo   ---- paste inside server { } ----------------------------------------
call "!QS_PHP!" -d display_errors=stderr -d display_startup_errors=0 -r "require $argv[1]; echo generate_nginx_config($argv[2], strlen($argv[3]) ? $argv[3] : null);" -- "!SECURE_DIR!\src\functions\NginxConfig.php" "!PUBLIC_SPACE!" "!NGINX_SIZE!" 2>nul
if errorlevel 1 goto :nginx_refused
echo   ---------------------------------------------------------------------
echo.
echo   Your server { } block needs three things, all required: the routes above,
echo   pasted, and the two below. The client_max_body_size line goes in the
echo   server block itself, or inside its location ~ \.php$ block: the routes
echo   carry the same line, but nginx applies the limit of every location a
echo   request passes, and an upload ends in the block that runs PHP. The named
echo   location's fastcgi_pass line is copied from that location ~ \.php$ block.
echo.
REM The server block's own body-size line: the size typed, else the one the
REM generator took, which this same php computes.
call "!QS_PHP!" -d display_errors=stderr -d display_startup_errors=0 -r "require $argv[1]; echo '      client_max_body_size ', (strlen($argv[2]) ? $argv[2] : qs_nginx_client_max_body_size()), ';', PHP_EOL;" -- "!SECURE_DIR!\src\functions\uploadLimits.php" "!NGINX_SIZE!" 2>nul
echo.
echo       location @quicksite_project {
echo           include        fastcgi_params;
if defined PUBLIC_SPACE (
    echo           fastcgi_param  SCRIPT_FILENAME $document_root/!PUBLIC_SPACE!/p/index.php;
) else (
    echo           fastcgi_param  SCRIPT_FILENAME $document_root/p/index.php;
)
echo           fastcgi_pass   COPY_THIS_FROM_YOUR_OWN_php_BLOCK;
echo       }
echo.
echo   Leave SCRIPT_FILENAME as printed: nothing of the request goes into it.
echo   Then test and reload nginx, and open /admin/ in a browser: signed out, the
echo   panel checks every route from the browser.
goto :eof

:nginx_refused
echo.
echo   X The routes could not be generated. A size is a number, or a number and
echo     k, m or g, as in 51m.
goto :eof

REM ==========================================================
REM Item 14 - the preview addresses
REM ==========================================================
REM On one address a browser takes the panel and every project's pages for one
REM site. With hosts.php a project's pages answer on that project's host and
REM nowhere else, the panel on its own and nowhere else, and the browser keeps
REM them apart (hosts.php.example says all of it). This item writes the two names
REM and says what must be true of them; the web server's line is no script's to
REM make.
REM
REM A hosts.php THAT IS THERE AND WRONG STOPS EVERY REQUEST, the panel's too. So:
REM   - its rule is QuickSite's own, asked and never written here a second time
REM     (:hosts_ask);
REM   - the file goes in whole, in one move, once its very text was found right
REM     (:hosts_write). Whatever fails before that move, or stops this script,
REM     leaves what was there;
REM   - and a wrong file is told as one, never as one address.
REM
REM NOTHING TYPED REACHES THE FILE, A COMMAND LINE OR PHP before it holds only
REM what a host is written with (:hosts_plain). The helpers below take their
REM values in variables, never as call arguments: call reads its arguments twice.

REM HOSTS_IS: the first word of QuickSite's rule about question HA_1 and its
REM values HA_2 and HA_3 (qs_hosts_setup, previewHostsSetup.php), empty when
REM nothing could be asked; HOSTS_KEY, HOSTS_MUST, HOSTS_PANEL and HOSTS_PROJECTS
REM what goes with it. They reach PHP by its environment, never on the command
REM line, which call reads twice: a path may hold a % or a ^. No exclamation mark
REM in the PHP: delayed expansion would eat it.
:hosts_ask
set "HOSTS_IS="
set "HOSTS_KEY="
set "HOSTS_MUST="
set "HOSTS_PANEL="
set "HOSTS_PROJECTS="
if not defined QS_PHP goto :eof
set "HA_PHP=!SECURE_DIR!\src\functions\previewHostsSetup.php"
if not exist "!HA_PHP!" goto :eof
set "HA_OUT=%TEMP%\qs_setup_hosts_answer.txt"
call "!QS_PHP!" -d display_errors=stderr -d display_startup_errors=0 -r "require getenv('HA_PHP'); echo qs_hosts_setup([getenv('HA_1'), (string) getenv('HA_2'), (string) getenv('HA_3')]);" <nul >"!HA_OUT!" 2>nul
for /f "usebackq tokens=1* delims==" %%a in ("!HA_OUT!") do (
    if "%%a"=="is" set "HOSTS_IS=%%b"
    if "%%a"=="key" set "HOSTS_KEY=%%b"
    if "%%a"=="must" set "HOSTS_MUST=%%b"
    if "%%a"=="panel" set "HOSTS_PANEL=%%b"
    if "%%a"=="projects" set "HOSTS_PROJECTS=%%b"
)
del "!HA_OUT!" 2>nul
goto :eof

REM HOSTS_NOW, what stands: one (no file: one address), right, wrong, unread, or
REM unasked (a file nothing could be asked about); and its line of the menu.
:hosts_read
set "HOSTS_FILE=!SECURE_DIR!\management\config\hosts.php"
set "HOSTS_NOW=one"
set "HOSTS_LABEL=one address  (default - hosts.php not created; the panel and the projects together)"
REM A link that leads nowhere does not exist for "if exist", and stops every
REM request as any file PHP cannot read: dir sees it.
if not exist "!HOSTS_FILE!" (
    dir /a /b "!HOSTS_FILE!" >nul 2>&1
    if errorlevel 1 goto :eof
)
set "HA_1=file"
set "HA_2=!HOSTS_FILE!"
set "HA_3="
call :hosts_ask
set "HOSTS_NOW=unasked"
set "HOSTS_LABEL=hosts.php is there, and could not be checked  (item 14)"
if "!HOSTS_IS!"=="right" (
    set "HOSTS_NOW=right"
    set "HOSTS_LABEL=!HOSTS_PANEL!  and each project at !HOSTS_PROJECTS!"
)
if "!HOSTS_IS!"=="wrong" (
    set "HOSTS_NOW=wrong"
    set "HOSTS_LABEL=hosts.php is WRONG, and every request is stopped  (item 14)"
)
if "!HOSTS_IS!"=="unread" (
    set "HOSTS_NOW=unread"
    set "HOSTS_LABEL=hosts.php CANNOT BE READ: PHP then stops every request  (item 14)"
)
goto :eof

REM What the addresses mean for somebody else who may come in (item 5), once
REM :hosts_read has run. SAID=yes when there is something to say: nothing is said
REM where the previews are on another domain than the panel's, or nothing can be
REM told.
:say_who_may_come
set "SAID=no"
if "!HOSTS_NOW!"=="one" (
    echo   ^^! On this installation a project's pages answer at the panel's own address.
    echo     Whoever can change a page could act as anybody who opens it. Open it only to
    echo     people you would give your own password, or set preview addresses ^(item 14^).
    set "SAID=yes"
)
if not "!HOSTS_NOW!"=="right" goto :eof
set "HP_PANEL=!HOSTS_PANEL!"
set "HP_PROJECTS=!HOSTS_PROJECTS!"
call :hosts_parts
if not "!HP_KIND!"=="under" goto :eof
echo   ^^! On this installation the previews are under the panel's domain. A page can
echo     write a cookie the panel receives: that is for people of your own. For anybody
echo     who asks, have the previews on another domain (item 14).
set "SAID=yes"
goto :eof

REM HT_VALUE without the spaces around it, in lower case, as the engine compares
REM a host. A replacement in cmd ignores the case it looks for, so each letter put
REM in its own place is lowered.
:hosts_typed
if not defined HT_VALUE goto :eof
if "!HT_VALUE:~0,1!"==" " (
    set "HT_VALUE=!HT_VALUE:~1!"
    goto :hosts_typed
)
:hosts_typed_end
if not defined HT_VALUE goto :eof
if "!HT_VALUE:~-1!"==" " (
    set "HT_VALUE=!HT_VALUE:~0,-1!"
    goto :hosts_typed_end
)
for %%L in (a b c d e f g h i j k l m n o p q r s t u v w x y z) do set "HT_VALUE=!HT_VALUE:%%L=%%L!"
goto :eof

REM errorlevel 0 when HT_VALUE holds nothing but what a host is written with:
REM letters, digits, dots, hyphens, a port after a colon, the brackets of a
REM numbered address; and, with HT_STAR set to yes, the star of the projects' name.
REM The value is written to a file and matched there, never passed on a command
REM line; the letters are spelled out because findstr's [a-z] matches more. The
REM brackets are taken out first: findstr has no way to name both in a set.
:hosts_plain
if not defined HT_VALUE exit /b 1
if not "!HT_VALUE:~260!"=="" exit /b 1
set "HP_TEXT=!HT_VALUE!"
if not "!HT_STAR!"=="yes" (
    set "HP_TEXT=!HP_TEXT:[=!"
    if defined HP_TEXT set "HP_TEXT=!HP_TEXT:]=!"
)
if not defined HP_TEXT exit /b 1
set "HP_SET=abcdefghijklmnopqrstuvwxyz0123456789.:"
if "!HT_STAR!"=="yes" set "HP_SET=!HP_SET!*"
set "HP_TMP=%TEMP%\qs_setup_hosts_typed.txt"
>"!HP_TMP!" echo(!HP_TEXT!
findstr /r /x /c:"[!HP_SET!-]*" "!HP_TMP!" >nul 2>&1
set "HP_SHAPE=!errorlevel!"
del "!HP_TMP!" 2>nul
exit /b !HP_SHAPE!

REM The one PowerShell script that reads and writes the file's text. HL_DO is look
REM or write; it takes its values from the environment, never from its own text.
REM   look   the values as the file's own lines write them, one plain line for
REM          each: HL_PANEL and HL_PROJECTS
REM   write  the text with the values HL_NEW_PANEL and HL_NEW_PROJECTS, in
REM          hosts.php.new: a text of this script's where there is no hosts.php,
REM          else the file's own, every byte of it but the two values
REM HL_CODE: 0 done; 3 the file has not exactly one plain line for each; 4 it is a
REM link, or no file; anything else, it could not be read or written.
REM Every '<', '>' and '|' below sits inside double quotes, or behind a caret.
:hosts_lines
set "HL_FILE=!HOSTS_FILE!"
set "HL_OUT=%TEMP%\qs_setup_hosts_lines.txt"
set "HL_PANEL="
set "HL_PROJECTS="
del "!HL_OUT!" 2>nul
set "HL_PS=%TEMP%\qs_setup_hosts.ps1"
echo $ErrorActionPreference = 'Stop' > "!HL_PS!"
echo $f = $env:HL_FILE; $e = [Text.Encoding]::GetEncoding(28591) >> "!HL_PS!"
echo $new = @{ panel = $env:HL_NEW_PANEL; projects = $env:HL_NEW_PROJECTS } >> "!HL_PS!"
echo $t = "<?php`n// The hosts of this installation, written by setup (item 14, Preview addresses).`n// What each key holds, pass_minutes among them: hosts.php.example, beside this file.`nreturn [`n    'panel' => '',`n    'projects' => '',`n];`n" >> "!HL_PS!"
echo $i = Get-Item -LiteralPath $f -Force -ErrorAction SilentlyContinue >> "!HL_PS!"
echo if ($i) { if ($i.PSIsContainer -or ($i.Attributes -band [IO.FileAttributes]::ReparsePoint)) { exit 4 }; $t = $e.GetString([IO.File]::ReadAllBytes($f)) } >> "!HL_PS!"
echo $p = "(?m)^([ \t]*'(panel|projects)'[ \t]*=>[ \t]*')([^'\\\r\n]*)('[ \t]*,?[ \t]*((//|#)[^\r\n]*)?\r?)$" >> "!HL_PS!"
echo $m = [regex]::Matches($t, $p) >> "!HL_PS!"
echo if ($m.Count -ne 2 -or $m[0].Groups[2].Value -ceq $m[1].Groups[2].Value) { exit 3 } >> "!HL_PS!"
echo if ($env:HL_DO -ne 'write') { [IO.File]::WriteAllLines($env:HL_OUT, [string[]]@($m[0], $m[1] ^| ForEach-Object { $_.Groups[2].Value + '=' + $_.Groups[3].Value }), $e); exit 0 } >> "!HL_PS!"
echo foreach ($k in 1, 0) { $g = $m[$k].Groups[3]; $t = $t.Remove($g.Index, $g.Length).Insert($g.Index, $new[$m[$k].Groups[2].Value]) } >> "!HL_PS!"
echo [IO.File]::WriteAllBytes($f + '.new', $e.GetBytes($t)) >> "!HL_PS!"
powershell -NoProfile -ExecutionPolicy Bypass -File "!HL_PS!" <nul >nul 2>&1
set "HL_CODE=!errorlevel!"
del "!HL_PS!" 2>nul
if not exist "!HL_OUT!" goto :eof
for /f "usebackq tokens=1* delims==" %%a in ("!HL_OUT!") do (
    if "%%a"=="panel" set "HL_PANEL=%%b"
    if "%%a"=="projects" set "HL_PROJECTS=%%b"
)
del "!HL_OUT!" 2>nul
goto :eof

REM HW_DONE=yes once hosts.php says HP_PANEL and HP_PROJECTS. The text is written
REM beside the file first and read there by QuickSite's own rule: only one it finds
REM right, saying these very names, is moved into the file's place. Whatever fails
REM leaves what was there; HOSTS_MUST says why when the rule did.
:hosts_write
set "HW_DONE=no"
set "HOSTS_KEY="
set "HOSTS_MUST="
set "HW_NEW=!HOSTS_FILE!.new"
REM Never del on a folder: it asks a question, which takes the next answer, and
REM empties it.
if exist "!HW_NEW!\" goto :eof
del "!HW_NEW!" 2>nul
if exist "!HW_NEW!" goto :eof
set "HL_DO=write"
set "HL_NEW_PANEL=!HP_PANEL!"
set "HL_NEW_PROJECTS=!HP_PROJECTS!"
call :hosts_lines
if not "!HL_CODE!"=="0" goto :hosts_write_drop
set "HA_1=file"
set "HA_2=!HW_NEW!"
set "HA_3="
call :hosts_ask
if "!HOSTS_IS!"=="wrong" goto :hosts_write_drop
if not "!HOSTS_IS!"=="right" (
    set "HOSTS_MUST=PHP could not read the new file"
    goto :hosts_write_drop
)
if not "!HOSTS_PANEL! !HOSTS_PROJECTS!"=="!HP_PANEL! !HP_PROJECTS!" (
    set "HOSTS_MUST=PHP does not read these two lines as what the file returns"
    goto :hosts_write_drop
)
move /y "!HW_NEW!" "!HOSTS_FILE!" >nul 2>&1
if not errorlevel 1 set "HW_DONE=yes"
:hosts_write_drop
del "!HW_NEW!" 2>nul
goto :eof

REM HN_VALUE without its port, nor a dot at its end.
:host_name
if "!HN_VALUE:~-1!"=="]" goto :eof
if "!HN_VALUE:~0,1!"=="[" (
    for /f "delims=]" %%a in ("!HN_VALUE!") do set "HN_VALUE=%%a]"
    goto :eof
)
for /f "delims=:" %%a in ("!HN_VALUE!") do set "HN_VALUE=%%a"
if "!HN_VALUE:~-1!"=="." set "HN_VALUE=!HN_VALUE:~0,-1!"
goto :eof

REM HN_LAST and HN_BEFORE: the last two parts of the name HN_VALUE.
:host_tail
set "HN_LAST="
set "HN_BEFORE="
:host_tail_next
for /f "tokens=1* delims=." %%a in ("!HN_VALUE!") do (
    set "HN_BEFORE=!HN_LAST!"
    set "HN_LAST=%%a"
    set "HN_VALUE=%%b"
)
if defined HN_VALUE goto :host_tail_next
goto :eof

REM The parts of HP_PANEL and HP_PROJECTS that are shown: HP_NAME and HP_BARE, the two
REM without a port; HP_START and HP_REST, what stands before and after the star;
REM HP_SAMPLE, a project's host to try, its path after it.
REM
REM And HP_KIND: another when the two names have not the same last two parts, else
REM under. It is asked to be wrong on one side alone: names of one domain always
REM share its last two parts, so "another" is never said of them, while two domains
REM under one ending of two parts (.co.uk) are told as one. A name of one part
REM (localhost) is compared by it.
:hosts_parts
set "HN_VALUE=!HP_PANEL!"
call :host_name
set "HP_NAME=!HN_VALUE!"
set "HN_VALUE=!HP_PROJECTS!"
call :host_name
set "HP_BARE=!HN_VALUE!"
set "HP_REST=!HP_BARE:*.=!"
for /f "delims=." %%a in ("!HP_BARE!") do set "HP_START=%%a"
set "HP_START=!HP_START:~0,-1!"
set "HP_SAMPLE=!HP_START!qs-check.!HP_PROJECTS:*.=!"
set "HP_SPACE="
if defined PUBLIC_SPACE set "HP_SPACE=/!PUBLIC_SPACE!"
set "HP_KIND=another"
if "!HP_NAME:~0,1!"=="[" goto :eof
set "HN_VALUE=!HP_NAME!"
call :host_tail
set "HP_LAST=!HN_LAST!"
set "HP_BEFORE=!HN_BEFORE!"
set "HN_VALUE=!HP_REST!"
call :host_tail
if /i not "!HP_LAST!"=="!HN_LAST!" goto :eof
if not defined HP_BEFORE set "HP_KIND=under"
if not defined HN_BEFORE set "HP_KIND=under"
if /i "!HP_BEFORE!"=="!HN_BEFORE!" set "HP_KIND=under"
goto :eof

:item_hosts
call :read_state
call :hosts_read
set "HP_ELSEWHERE="
if "!HOSTS_NOW!"=="wrong" if defined HOSTS_KEY if not "!HOSTS_KEY!"=="panel" if not "!HOSTS_KEY!"=="projects" set "HP_ELSEWHERE=!HOSTS_KEY!"
set "HP_SAID="
if "!HOSTS_NOW!"=="right" set "HP_SAID=!HOSTS_PANEL! !HOSTS_PROJECTS!"
echo.
echo Preview addresses
echo.
echo   Where each project's pages answer. A browser keeps two hosts apart as it keeps
echo   two sites apart, so there are three kinds of installation:
echo.
echo     - one address: nothing is apart. For people you would give your own password
echo     - previews under the panel's domain: apart, but for cookies. For your own people
echo     - previews on another domain: the panel is wholly apart. For people you do not know
echo.
if "!HOSTS_NOW!"=="one" echo   Currently: one address  (there is no hosts.php)
if "!HOSTS_NOW!"=="right" (
    echo   Currently: the panel at    !HOSTS_PANEL!
    echo              the projects at !HOSTS_PROJECTS!
)
if "!HOSTS_NOW!"=="wrong" (
    echo   Currently: X hosts.php is WRONG, and every request is stopped, the panel's too
    call :hosts_fault
)
if "!HOSTS_NOW!"=="unread" echo   Currently: X hosts.php CANNOT BE READ. PHP stops every request when it cannot read it.
if "!HOSTS_NOW!"=="unasked" echo   Currently: ? hosts.php is there, and QuickSite's rule could not be asked about it
echo.

if not exist "!CONFIG_DIR!" (
    echo   X Error: config folder not found: !CONFIG_DIR!
    goto :eof
)

REM The rule is QuickSite's, and PHP answers for it: without it nothing is written.
REM A file is still removed.
set "HP_PHP=yes"
set "HA_1=panel"
set "HA_2=localhost"
set "HA_3="
call :hosts_ask
if "!HOSTS_IS!"=="right" goto :hosts_look
set "HP_PHP=no"
if defined QS_PHP (
    echo   X QuickSite's own rule could not be asked with !QS_PHP!, so nothing can be
    echo     written. To name another php before setup.bat:
) else (
    echo   X No php command was found, and the names are held to QuickSite's own rule
    echo     before they are written. Name one before setup.bat:
)
echo       Command Prompt:  set PHP=C:\path\to\php.exe
echo       PowerShell:      $env:PHP = 'C:\path\to\php.exe'
if "!HOSTS_NOW!"=="one" goto :eof
goto :hosts_leave

:hosts_look
set "HL_PANEL="
set "HL_PROJECTS="
if "!HOSTS_NOW!"=="one" goto :hosts_ask_panel
set "HL_DO=look"
call :hosts_lines
if defined HP_ELSEWHERE (
    echo   ^^! Setup changes the two names alone, and neither is what is wrong here. Correct
    echo     it by hand:
    goto :hosts_leave_file
)
if "!HL_CODE!"=="4" (
    echo   ^^! hosts.php is a link, or no file: setup changes nothing through it. Edit what
    echo     it leads to by hand:
    goto :hosts_leave_file
)
REM A file whose lines say something else than what it returns is not one to change
REM by its lines.
if defined HP_SAID if not "!HP_SAID!"=="!HL_PANEL! !HL_PROJECTS!" set "HL_CODE=3"
if "!HL_CODE!"=="0" goto :hosts_ask_panel
if "!HL_CODE!"=="3" (
    echo   ^^! Setup does not write over this hosts.php: it changes the two lines it knows,
    echo     and this file has not one plain line for each. Set them by hand:
    echo       'panel' =^> 'quicksite.example.com',
    echo       'projects' =^> '*.preview.example.com',
) else (
    echo   ^^! This account cannot read hosts.php:
)
:hosts_leave_file
echo     !HOSTS_FILE!
:hosts_leave
echo.
set "HT_VALUE="
set /p "HT_VALUE=  none goes back to one address, Enter leaves the file as it is: "
call :hosts_typed
if "!HT_VALUE!"=="none" goto :hosts_none
goto :hosts_unchanged

:hosts_ask_panel
echo   For instance:             the panel                the projects
echo     on your own computer    quicksite.localhost      *.quicksite.localhost
echo     under one domain        quicksite.example.com    *.preview.example.com
echo     on another domain       quicksite.example.com    *.example-preview.net
echo.
set "HT_VALUE="
if "!HOSTS_NOW!"=="one" (
    set /p "HT_VALUE=  The panel's host, as its address bar shows it (Enter leaves one address): "
) else (
    echo   Type none to go back to one address.
    echo.
    set /p "HT_VALUE=  The panel's host (Enter keeps !HL_PANEL!): "
)
call :hosts_typed
if "!HT_VALUE!"=="none" goto :hosts_none
if not defined HT_VALUE if "!HOSTS_NOW!"=="one" (
    echo   + One address, as it was.
    goto :eof
)
set "HP_PANEL=!HT_VALUE!"
if not defined HP_PANEL set "HP_PANEL=!HL_PANEL!"
set "HT_VALUE=!HP_PANEL!"
call :hosts_typed
set "HT_STAR=no"
call :hosts_plain
if errorlevel 1 (
    set "HP_BAD=!HP_PANEL!"
    goto :hosts_not_plain
)
set "HA_1=panel"
set "HA_2=!HP_PANEL!"
set "HA_3="
call :hosts_ask
if not "!HOSTS_IS!"=="right" (
    set "HP_BAD=!HP_PANEL!"
    goto :hosts_rule_says
)

set "HT_VALUE="
if defined HL_PROJECTS (
    set /p "HT_VALUE=  A project's host, with its star (Enter keeps !HL_PROJECTS!): "
) else (
    set /p "HT_VALUE=  A project's host, a star in the place of its id (*.preview.example.com): "
)
call :hosts_typed
if "!HT_VALUE!"=="none" goto :hosts_none
if not defined HT_VALUE if not defined HL_PROJECTS (
    if not "!HOSTS_NOW!"=="one" goto :hosts_unchanged
    echo   + No name typed: one address, as it was.
    goto :eof
)
set "HP_PROJECTS=!HT_VALUE!"
if not defined HP_PROJECTS set "HP_PROJECTS=!HL_PROJECTS!"
set "HT_VALUE=!HP_PROJECTS!"
call :hosts_typed
set "HT_STAR=yes"
call :hosts_plain
if errorlevel 1 (
    set "HP_BAD=!HP_PROJECTS!"
    goto :hosts_not_plain
)
set "HA_1=hosts"
set "HA_2=!HP_PANEL!"
set "HA_3=!HP_PROJECTS!"
call :hosts_ask
if not "!HOSTS_IS!"=="right" (
    set "HP_BAD=!HP_PROJECTS!"
    goto :hosts_rule_says
)

call :hosts_parts
echo.
if "!HP_KIND!"=="another" (
    echo   + The previews are on another domain than the panel's, which is wholly apart from
    echo     them.
) else (
    echo   + The previews are under the panel's domain, as far as setup can tell: the pages
    echo     are apart, but one can write a cookie the panel receives. For people of your own.
)
echo.
if "!HOSTS_NOW!"=="right" if "!HP_PANEL! !HP_PROJECTS!"=="!HL_PANEL! !HL_PROJECTS!" (
    echo   + Unchanged. To see that a project's host answers, open this in a new tab, with
    echo     http:// or https:// in front: the tab stays empty.
    echo     !HP_SAMPLE!!HP_SPACE!/p/qs_routes_check
    goto :eof
)

REM What must be true of these names, said before anything is written. nginx takes a
REM star for the whole of a name's first part alone: after a start, the names are a
REM pattern. Its caret comes from a variable: beside an exclamation mark, cmd eats one.
set "HP_CARET=^"
set "HP_NGINX=!HP_BARE!"
if defined HP_START set "HP_NGINX=~!HP_CARET!!HP_START![a-z0-9-]+\.!HP_REST:.=\.!$"
set "HP_LOCAL=no"
if /i "!HP_REST!"=="localhost" set "HP_LOCAL=yes"
if /i "!HP_REST:~-10!"==".localhost" set "HP_LOCAL=yes"
echo   Before this is written, all of this must be true already:
echo.
if "!HP_LOCAL!"=="yes" (
    echo     - The names. A browser finds a name that ends in .localhost by itself, with no
    echo       record and no certificate, and always on the computer it runs on: from any
    echo       other computer these addresses lead nowhere.
) else (
    echo     - The record. *.!HP_REST! leads to this server: one wildcard record holds
    echo       every project's name.
    echo     - Over HTTPS, a certificate that covers !HP_NAME! and *.!HP_REST!.
)
echo     - The web server answers these names from this same public folder:
echo         Apache   ServerName  !HP_NAME!
echo                  ServerAlias !HP_BARE!
echo         nginx    server_name !HP_NAME! !HP_NGINX!;
echo       WAMP: these lines go in the installation's block of httpd-vhosts.conf. Then
echo       restart the web server.
echo     - A server in front of this one (a proxy, for one) hands on the host the browser
echo       asked for, its port with it. The trial below can pass without that, and once
echo       this is written every request would then be refused.
echo     - A site of your own in the public folder answers on a project's host too, as one
echo       with its pages: give it a virtual host of its own.
echo.
echo   Try them now, in a new tab, with http:// or https:// in front, as your panel has:
echo.
echo     !HP_SAMPLE!!HP_SPACE!/p/qs_routes_check
if "!HOSTS_NOW!"=="one" (
    echo         a tab that stays empty, with no warning: the name answers.
) else if "!HOSTS_NOW!"=="right" (
    echo         a tab that stays empty where hosts.php holds this name already, and "This site is
    echo         not available" where it does not yet: either way, the name answers.
) else (
    echo         QuickSite's error page, which every address has while hosts.php is wrong: the
    echo         name answers.
)
echo     !HP_PANEL!!HP_SPACE!/admin/
echo         the panel. Once this is written it opens at this one host and at no other:
echo         not at a number, nor at another name of this server.
echo.
echo   Both answer under the panel's scheme: an HTTPS panel cannot show an HTTP page.
echo.
set "ANSWER="
set /p "ANSWER=  Write it? [y/N]: "
if /i "!ANSWER!"=="y" goto :hosts_go
if /i "!ANSWER!"=="yes" goto :hosts_go
goto :hosts_unchanged

:hosts_go
call :hosts_write
if "!HW_DONE!"=="yes" goto :hosts_written
echo   X Not written, and what was there is as it was.
if not defined HOSTS_MUST (
    echo     Is the disk full, hosts.php marked read only, or the folder closed to this
    echo     account? !CONFIG_DIR!
    goto :eof
)
call :hosts_fault
if exist "!HOSTS_FILE!" echo     Correct that in the file, then run this item again: !HOSTS_FILE!
goto :eof

:hosts_written
call :hosts_read
if not "!HOSTS_NOW!"=="right" (
    echo   X The file is written, and does not read as it should:
    call :hosts_fault
    echo     Run this item again, and type none to go back to one address.
    goto :eof
)
echo   + The panel at !HOSTS_PANEL!, each project at !HOSTS_PROJECTS!, from the next request on
echo.
echo   - Open the panel now, before you leave setup: !HOSTS_PANEL!!HP_SPACE!/admin/
echo     "This site is not available" there: a server in front does not hand on the host the
echo     browser asked for. This item again, and none, or remove the file:
echo     !HOSTS_FILE!
echo   - Register again, with a project's host: the return address you gave a sign-in
echo     provider for a project's pages, and an outside API's list of the origins it accepts.
echo   - QS_TRUSTED_HOSTS, if your web server sets it, is no longer read: this file says
echo     the hosts.
goto :eof

REM Back to one address.
:hosts_none
if "!HOSTS_NOW!"=="one" (
    echo   + One address already: there is no hosts.php.
    goto :eof
)
REM Never del on a folder: it asks a question, which takes the next answer, and
REM empties it.
if exist "!HOSTS_FILE!\" (
    echo   X A folder stands in the place of hosts.php: setup removes no folder. Move it away
    echo     by hand:
    echo     !HOSTS_FILE!
    goto :eof
)
echo.
echo   ^^! On one address a project's pages answer at the panel's own: whoever can change a
echo     page could act as anybody who opens it. Keep it for people you would give your own
echo     password. hosts.php is removed, with whatever else you wrote in it.
echo.
set "ANSWER="
set /p "ANSWER=  Go back to one address? [y/N]: "
if /i not "!ANSWER!"=="y" if /i not "!ANSWER!"=="yes" (
    echo   Unchanged.
    goto :eof
)
del /f "!HOSTS_FILE!" >nul 2>&1
if exist "!HOSTS_FILE!" (
    echo   X Could not remove it. Remove this file by hand:
    echo     !HOSTS_FILE!
    goto :eof
)
echo   + Preview addresses: one address, from the next request on
echo     What you registered with a project's host (a sign-in provider's return address,
echo     an outside API's list of origins) is registered again with the panel's.
goto :eof

REM What is wrong, in the engine's own words.
:hosts_fault
if defined HOSTS_KEY (
    echo     at its key !HOSTS_KEY!: !HOSTS_MUST!
) else (
    echo     !HOSTS_MUST!
)
goto :eof

:hosts_rule_says
echo   X Not a name QuickSite takes: !HP_BAD!
echo     '!HOSTS_KEY!': !HOSTS_MUST!.
goto :hosts_unchanged

:hosts_not_plain
echo   X Not a host's name: !HP_BAD!
echo     A host is letters, digits, dots and hyphens, its port after a colon when it has
echo     one, and nothing else of an address: no https://, no path.
if "!HT_STAR!"=="yes" echo     One star stands for the project's id.
goto :hosts_unchanged

:hosts_unchanged
if "!HOSTS_NOW!"=="wrong" (
    echo     Nothing was changed: every request is still stopped.
) else (
    echo     Nothing was changed.
)
goto :eof

REM ==========================================================
REM Landing page - first launch only, and only into an empty root
REM ==========================================================
REM QuickSite serves nothing at the web root by design, so a brand-new install
REM has nothing there and answers 403. That is correct and it looks broken,
REM which is the worst combination - hence a placeholder that says where the
REM panel is.
REM
REM TWO CONDITIONS, both required. It runs only on the FIRST setup launch, so
REM deleting the page is permanent rather than something the next run undoes;
REM and only when the root holds no index file of its own, so cloning QuickSite
REM onto a server that already has a site never overwrites that site's front
REM page.
:maybe_place_landing_page
if not "!FIRST_LAUNCH!"=="yes" goto :eof
call :resolve_init
if not exist "!SERVED_DIR!" goto :eof
set "QS_LANDING_SRC=!SECURE_DIR!\deploy\index.html.example"
if not exist "!QS_LANDING_SRC!" goto :eof
REM Any index.* at all - .php, .html, .htm, anything the server might pick as a
REM DirectoryIndex. If something is already there, it is not ours to touch.
if exist "!SERVED_DIR!\index.*" goto :eof
copy /y "!QS_LANDING_SRC!" "!SERVED_DIR!\index.html" >nul 2>&1
if errorlevel 1 goto :eof
echo.
echo   + Added a placeholder page at the web root
echo     The root serves nothing by default, so it would answer 403.
echo     Delete or replace !PUBLIC_FOLDER_NAME!\index.html when you put
echo     your own site there - nothing depends on it.
goto :eof

REM ==========================================================
REM Embed policy - the install-wide iframe sandbox rules
REM ==========================================================
REM One file for the whole installation (embed-policy.json) decides which hosts
REM an iframe in ANY project may embed with extra sandbox permissions. It is set
REM at deployment and the panel only READS it - no user, owner or admin can
REM widen it, which is the whole reason it is here rather than per project.
REM
REM Created from the shipped .example the first time setup runs, and NEVER
REM overwritten afterwards, so a deployer's own edits are safe. An absent file
REM means the strictest sandbox - every embed blocked - so the .example ships
REM the YouTube default (a common host).
:maybe_create_embed_policy
set "QS_EMBED_DIR=!SECURE_DIR!\management\config"
if not exist "!QS_EMBED_DIR!" goto :eof
set "QS_EMBED_LIVE=!QS_EMBED_DIR!\embed-policy.json"
set "QS_EMBED_EX=!QS_EMBED_DIR!\embed-policy.json.example"
if exist "!QS_EMBED_LIVE!" goto :eof
if not exist "!QS_EMBED_EX!" goto :eof
copy /y "!QS_EMBED_EX!" "!QS_EMBED_LIVE!" >nul 2>&1
if errorlevel 1 goto :eof
echo.
echo   + Created the install-wide embed policy
echo     Which hosts an iframe may embed lives in
echo     !SECURE_FOLDER_NAME!\management\config\embed-policy.json - edit that file
echo     to allow more hosts. The admin panel only shows it, read-only.
goto :eof

REM Where init.php lives right now (it moves with the URL space).
:resolve_init
if "!PUBLIC_SPACE!"=="" (
    set "INIT_FILE=!PUBLIC_DIR!\init.php"
    set "SERVED_DIR=!PUBLIC_DIR!"
) else (
    set "INIT_FILE=!PUBLIC_DIR!\!PUBLIC_SPACE!\init.php"
    set "SERVED_DIR=!PUBLIC_DIR!\!PUBLIC_SPACE!"
)
goto :eof

REM ==========================================================
REM Item 1 - public folder name
REM ==========================================================
:item_public
echo.
echo Public folder name
echo.
echo   Your vhost DocumentRoot must point at this folder. If the vhost
echo   expects a specific name (e.g. "www", "www.example.com",
echo   "public_html"), rename it here.
echo.
echo   Current name: !PUBLIC_FOLDER_NAME!
echo.

set "NEW_PUBLIC_NAME=!ARG_PUBLIC!"
if "!NEW_PUBLIC_NAME!"=="" set /p "NEW_PUBLIC_NAME=  New name (Enter to keep '!PUBLIC_FOLDER_NAME!'): "

if "!NEW_PUBLIC_NAME!"=="" (
    echo   OK Keeping "!PUBLIC_FOLDER_NAME!"
    goto :eof
)
if "!NEW_PUBLIC_NAME!"=="!PUBLIC_FOLDER_NAME!" (
    echo   OK Keeping "!PUBLIC_FOLDER_NAME!"
    goto :eof
)
echo "!NEW_PUBLIC_NAME!" | findstr /r "[/\\]" >nul 2>&1
if !errorlevel! equ 0 (
    echo   X Error: folder name cannot contain slashes
    goto :eof
)
if "!NEW_PUBLIC_NAME!"=="!SECURE_FOLDER_NAME!" (
    echo   X Error: cannot use the same name as the secure folder
    goto :eof
)
if not exist "!PUBLIC_DIR!" (
    echo   X Error: public folder "!PUBLIC_FOLDER_NAME!" not found
    goto :eof
)
if exist "!SCRIPT_DIR!!NEW_PUBLIC_NAME!" (
    echo   X Error: "!NEW_PUBLIC_NAME!" already exists
    goto :eof
)

rename "!PUBLIC_DIR!" "!NEW_PUBLIC_NAME!"
if errorlevel 1 (
    echo   X Failed to rename. Check permissions or close open files.
    goto :eof
)
set "PUBLIC_DIR=!SCRIPT_DIR!!NEW_PUBLIC_NAME!"
set "PUBLIC_FOLDER_NAME=!NEW_PUBLIC_NAME!"

call :resolve_init
if exist "!INIT_FILE!" call :update_init_constant "!INIT_FILE!" "PUBLIC_FOLDER_NAME" "!NEW_PUBLIC_NAME!"
echo   + Renamed to !NEW_PUBLIC_NAME!
goto :eof

REM ==========================================================
REM Item 2 - secure folder name
REM ==========================================================
:item_secure
echo.
echo Secure folder name
echo.
echo   The secure folder holds the QuickSite engine and every project's
echo   data. It is never served. Rename it for obscurity, or nest it.
echo   Examples: "backend", "app", "backends/project1"
echo.
echo   Current name: !SECURE_FOLDER_NAME!
echo.

set "NEW_SECURE_NAME="
set /p "NEW_SECURE_NAME=  New name (Enter to keep '!SECURE_FOLDER_NAME!'): "

if "!NEW_SECURE_NAME!"=="" (
    echo   OK Keeping "!SECURE_FOLDER_NAME!"
    goto :eof
)
if "!NEW_SECURE_NAME!"=="!SECURE_FOLDER_NAME!" (
    echo   OK Keeping "!SECURE_FOLDER_NAME!"
    goto :eof
)
if "!NEW_SECURE_NAME!"=="!PUBLIC_FOLDER_NAME!" (
    echo   X Error: cannot use the same name as the public folder
    goto :eof
)
if not exist "!SECURE_DIR!" (
    echo   X Error: secure folder "!SECURE_FOLDER_NAME!" not found
    goto :eof
)

REM Move via PowerShell (supports nested paths like backends/project1)
echo   Renaming: !SECURE_FOLDER_NAME! -^> !NEW_SECURE_NAME!
set "PS_SEC_TEMP=%TEMP%\qs_setup_secure.ps1"
echo $src = '!SECURE_DIR!' -replace '/','\' > "%PS_SEC_TEMP%"
echo $name = '!NEW_SECURE_NAME!' -replace '\\','/' >> "%PS_SEC_TEMP%"
echo $root = '%SCRIPT_DIR%'.TrimEnd('\') >> "%PS_SEC_TEMP%"
echo $dest = Join-Path $root ($name -replace '/','\') >> "%PS_SEC_TEMP%"
echo $segments = ($name -split '/').Count >> "%PS_SEC_TEMP%"
echo if ($segments -gt 5) { Write-Host '  X Error: path too deep (max 5 levels)'; exit 1 } >> "%PS_SEC_TEMP%"
echo if ((Test-Path $dest) -and -not $src.StartsWith($dest + '\')) { >> "%PS_SEC_TEMP%"
echo   Write-Host '  X Error: destination already exists'; exit 1 >> "%PS_SEC_TEMP%"
echo } >> "%PS_SEC_TEMP%"
echo $parent = Split-Path $dest >> "%PS_SEC_TEMP%"
echo if ($src.StartsWith($dest + '\')) { >> "%PS_SEC_TEMP%"
echo   # Un-nesting (e.g. secure/test -^> secure): target is ancestor of source >> "%PS_SEC_TEMP%"
echo   $tmp = Join-Path $root '.secure_move_tmp' >> "%PS_SEC_TEMP%"
echo   Move-Item $src $tmp >> "%PS_SEC_TEMP%"
echo   $cleanDir = Split-Path $src >> "%PS_SEC_TEMP%"
echo   while ($cleanDir -ne $root -and (Test-Path $cleanDir)) { >> "%PS_SEC_TEMP%"
echo     if ((Get-ChildItem $cleanDir -Force).Count -eq 0) { >> "%PS_SEC_TEMP%"
echo       Remove-Item $cleanDir >> "%PS_SEC_TEMP%"
echo       $cleanDir = Split-Path $cleanDir >> "%PS_SEC_TEMP%"
echo     } else { break } >> "%PS_SEC_TEMP%"
echo   } >> "%PS_SEC_TEMP%"
echo   Move-Item $tmp $dest >> "%PS_SEC_TEMP%"
echo } elseif ($dest.StartsWith($src + '\')) { >> "%PS_SEC_TEMP%"
echo   # Self-nesting (e.g. secure -^> secure/test) >> "%PS_SEC_TEMP%"
echo   $tmp = Join-Path $root '.secure_move_tmp' >> "%PS_SEC_TEMP%"
echo   Move-Item $src $tmp >> "%PS_SEC_TEMP%"
echo   if ($parent) { New-Item -ItemType Directory -Path $parent -Force ^| Out-Null } >> "%PS_SEC_TEMP%"
echo   Move-Item $tmp $dest >> "%PS_SEC_TEMP%"
echo } elseif ($parent -and -not (Test-Path $parent)) { >> "%PS_SEC_TEMP%"
echo   New-Item -ItemType Directory -Path $parent -Force ^| Out-Null >> "%PS_SEC_TEMP%"
echo   Move-Item $src $dest >> "%PS_SEC_TEMP%"
echo } else { >> "%PS_SEC_TEMP%"
echo   Move-Item $src $dest >> "%PS_SEC_TEMP%"
echo } >> "%PS_SEC_TEMP%"
echo # Cleanup empty parent directories from the old nested path >> "%PS_SEC_TEMP%"
echo $oldParent = Split-Path $src >> "%PS_SEC_TEMP%"
echo while ($oldParent -ne $root -and (Test-Path $oldParent)) { >> "%PS_SEC_TEMP%"
echo   if ((Get-ChildItem $oldParent -Force).Count -eq 0) { >> "%PS_SEC_TEMP%"
echo     Remove-Item $oldParent >> "%PS_SEC_TEMP%"
echo     $oldParent = Split-Path $oldParent >> "%PS_SEC_TEMP%"
echo   } else { break } >> "%PS_SEC_TEMP%"
echo } >> "%PS_SEC_TEMP%"
echo Write-Host "  + Renamed to $name" >> "%PS_SEC_TEMP%"
REM nginx: the routes item 12 prints name nothing of this folder, so a rename
REM changes nothing there. A server block set up by an earlier version may still
REM include a routes file INSIDE the secure folder, which has now moved.
echo if (Test-Path (Join-Path $dest 'nginx\dynamic_routes.conf')) { >> "%PS_SEC_TEMP%"
echo   Write-Host "" >> "%PS_SEC_TEMP%"
echo   Write-Host "  ! nginx: this installation holds a routes file of an earlier version" >> "%PS_SEC_TEMP%"
echo   Write-Host "    (nginx\dynamic_routes.conf in the secure folder). If your server block" >> "%PS_SEC_TEMP%"
echo   Write-Host "    includes it, that line names a folder that moved: run item 12, paste" >> "%PS_SEC_TEMP%"
echo   Write-Host "    the routes it prints in its place, then delete that nginx folder." >> "%PS_SEC_TEMP%"
echo } >> "%PS_SEC_TEMP%"
echo exit 0 >> "%PS_SEC_TEMP%"

powershell -NoProfile -ExecutionPolicy Bypass -File "%PS_SEC_TEMP%" <nul
if errorlevel 1 (
    del "%PS_SEC_TEMP%" 2>nul
    goto :eof
)
del "%PS_SEC_TEMP%" 2>nul

set "SECURE_FOLDER_NAME=!NEW_SECURE_NAME!"
set "SECURE_DIR=!SCRIPT_DIR!!NEW_SECURE_NAME!"

call :resolve_init
if exist "!INIT_FILE!" call :update_init_constant "!INIT_FILE!" "SECURE_FOLDER_NAME" "!NEW_SECURE_NAME!"
goto :eof

REM ==========================================================
REM Item 3 - URL space / prefix
REM ==========================================================
:item_space
echo.
echo URL space / prefix
echo.
echo   A URL space serves the site from a subdirectory of the domain.
echo   Example: "web" makes the site http://your-domain/web/
echo.

if "!PUBLIC_SPACE!"=="" goto :space_none_set

echo   Current space: !PUBLIC_SPACE!
echo.
echo   Enter a new space, type "none" to remove it, or press Enter
echo   to keep the current one.
echo.
set "SPACE_INPUT="
set /p "SPACE_INPUT=  Space: "
if "!SPACE_INPUT!"=="" (
    echo   OK Keeping "!PUBLIC_SPACE!"
    goto :eof
)
if "!SPACE_INPUT!"=="!PUBLIC_SPACE!" (
    echo   OK Keeping "!PUBLIC_SPACE!"
    goto :eof
)
if /i "!SPACE_INPUT!"=="none" (
    set "DESIRED_SPACE="
) else (
    set "DESIRED_SPACE=!SPACE_INPUT!"
)
goto :space_apply

:space_none_set
echo   No space currently set - the site serves from the domain root.
echo.
set "SPACE_INPUT="
set /p "SPACE_INPUT=  Space (Enter to keep serving from the root): "
if "!SPACE_INPUT!"=="" (
    echo   OK No space - serving from the root
    goto :eof
)
set "DESIRED_SPACE=!SPACE_INPUT!"

:space_apply
REM Everything the space change touches, in one PowerShell pass: validation,
REM the file moves, the init.php constant, and the .htaccess routing.
set "PS_SPACE_TEMP=%TEMP%\qs_setup_space.ps1"

echo $publicDir = '!PUBLIC_DIR!' > "%PS_SPACE_TEMP%"
echo $oldSpace = '!PUBLIC_SPACE!' >> "%PS_SPACE_TEMP%"
echo $newSpace = '!DESIRED_SPACE!' >> "%PS_SPACE_TEMP%"
echo $newSpace = $newSpace.Trim('/\') >> "%PS_SPACE_TEMP%"
echo if ($newSpace -and $newSpace -notmatch '^[a-zA-Z0-9._/\-]+$') { >> "%PS_SPACE_TEMP%"
echo   Write-Host '  X Error: invalid characters in space name' >> "%PS_SPACE_TEMP%"
echo   Write-Host '  Allowed: a-z A-Z 0-9 . - _ /' >> "%PS_SPACE_TEMP%"
echo   exit 1 >> "%PS_SPACE_TEMP%"
echo } >> "%PS_SPACE_TEMP%"
echo if ($newSpace -and ($newSpace -split '/').Count -gt 5) { >> "%PS_SPACE_TEMP%"
echo   Write-Host '  X Error: path too deep (max 5 levels)'; exit 1 >> "%PS_SPACE_TEMP%"
echo } >> "%PS_SPACE_TEMP%"
echo # Every segment is a folder name, and none is p: /p/^<projectId^>/ takes the >> "%PS_SPACE_TEMP%"
echo # project from the segment after the FIRST p, so a space holding one binds the wrong one. >> "%PS_SPACE_TEMP%"
echo $segs = $newSpace.Split('/') >> "%PS_SPACE_TEMP%"
echo if ($newSpace -and ($segs -contains '' -or $segs -contains '.' -or $segs -contains '..')) { >> "%PS_SPACE_TEMP%"
echo   Write-Host '  X Error: every segment of a space is a folder name (no empty segment, no . or ..)'; exit 1 >> "%PS_SPACE_TEMP%"
echo } >> "%PS_SPACE_TEMP%"
echo if ($newSpace -and $segs -ccontains 'p') { >> "%PS_SPACE_TEMP%"
echo   Write-Host '  X Error: a space cannot hold a segment named p - /p/ is where each project is served'; exit 1 >> "%PS_SPACE_TEMP%"
echo } >> "%PS_SPACE_TEMP%"
echo # Remove the old space (move files back to the public root) >> "%PS_SPACE_TEMP%"
echo if ($oldSpace) { >> "%PS_SPACE_TEMP%"
echo   $oldDir = Join-Path $publicDir ($oldSpace -replace '/','\') >> "%PS_SPACE_TEMP%"
echo   if (Test-Path $oldDir) { >> "%PS_SPACE_TEMP%"
echo     Get-ChildItem $oldDir -Force ^| ForEach-Object { Move-Item $_.FullName $publicDir -Force } >> "%PS_SPACE_TEMP%"
echo     $top = ($oldSpace -split '/')[0] >> "%PS_SPACE_TEMP%"
echo     Remove-Item (Join-Path $publicDir $top) -Recurse -Force -ErrorAction SilentlyContinue >> "%PS_SPACE_TEMP%"
echo   } >> "%PS_SPACE_TEMP%"
echo } >> "%PS_SPACE_TEMP%"
echo # Set the new space (move files into the space dir) >> "%PS_SPACE_TEMP%"
echo if ($newSpace) { >> "%PS_SPACE_TEMP%"
echo   $newDir = Join-Path $publicDir ($newSpace -replace '/','\') >> "%PS_SPACE_TEMP%"
echo   if (Test-Path $newDir) { Write-Host "  X Error: '$newSpace' already exists"; exit 1 } >> "%PS_SPACE_TEMP%"
echo   New-Item -ItemType Directory -Path $newDir -Force ^| Out-Null >> "%PS_SPACE_TEMP%"
echo   $top = ($newSpace -split '/')[0] >> "%PS_SPACE_TEMP%"
echo   Get-ChildItem $publicDir -Force ^| Where-Object { $_.Name -ne $top } ^| ForEach-Object { >> "%PS_SPACE_TEMP%"
echo     Move-Item $_.FullName $newDir -Force >> "%PS_SPACE_TEMP%"
echo   } >> "%PS_SPACE_TEMP%"
echo } >> "%PS_SPACE_TEMP%"
echo $initDir = if ($newSpace) { Join-Path $publicDir ($newSpace -replace '/','\') } else { $publicDir } >> "%PS_SPACE_TEMP%"
echo $initFile = Join-Path $initDir 'init.php' >> "%PS_SPACE_TEMP%"
echo if (Test-Path $initFile) { >> "%PS_SPACE_TEMP%"
echo   $c = Get-Content $initFile -Raw -Encoding UTF8 >> "%PS_SPACE_TEMP%"
echo   $c = $c -replace "define\('PUBLIC_FOLDER_SPACE',\s*'.*?'\)", "define('PUBLIC_FOLDER_SPACE', '$newSpace')" >> "%PS_SPACE_TEMP%"
echo   [IO.File]::WriteAllText($initFile, $c, (New-Object System.Text.UTF8Encoding $false)) >> "%PS_SPACE_TEMP%"
echo } >> "%PS_SPACE_TEMP%"
echo # Apache: retarget every FallbackResource to the new prefix. >> "%PS_SPACE_TEMP%"
echo # FallbackResource takes a URL path relative to the DocumentRoot, so each >> "%PS_SPACE_TEMP%"
echo # has to carry the space or Apache looks for the entry point where it no >> "%PS_SPACE_TEMP%"
echo # longer is. /p/ is in this list because /p/^<projectId^>/ is how EVERY >> "%PS_SPACE_TEMP%"
echo # project is served - miss it and the whole public surface 404s on a space >> "%PS_SPACE_TEMP%"
echo # install while /admin/ still works, which reads like a routing bug. >> "%PS_SPACE_TEMP%"
echo $prefix = if ($newSpace) { "/$newSpace" } else { '' } >> "%PS_SPACE_TEMP%"
echo foreach ($pair in @( >> "%PS_SPACE_TEMP%"
echo   @{ File=(Join-Path $initDir '.htaccess'); Fallback="$prefix/index.php" }, >> "%PS_SPACE_TEMP%"
echo   @{ File=(Join-Path $initDir 'p\.htaccess'); Fallback="$prefix/p/index.php" }, >> "%PS_SPACE_TEMP%"
echo   @{ File=(Join-Path $initDir 'management\.htaccess'); Fallback="$prefix/management/index.php" }, >> "%PS_SPACE_TEMP%"
echo   @{ File=(Join-Path $initDir 'admin\.htaccess'); Fallback="$prefix/admin/index.php" } >> "%PS_SPACE_TEMP%"
echo )) { >> "%PS_SPACE_TEMP%"
echo   if (Test-Path $pair.File) { >> "%PS_SPACE_TEMP%"
echo     $c = Get-Content $pair.File -Raw -Encoding UTF8 >> "%PS_SPACE_TEMP%"
echo     $c = $c -replace 'FallbackResource .*', ('FallbackResource ' + $pair.Fallback) >> "%PS_SPACE_TEMP%"
echo     [IO.File]::WriteAllText($pair.File, $c, (New-Object System.Text.UTF8Encoding $false)) >> "%PS_SPACE_TEMP%"
echo   } >> "%PS_SPACE_TEMP%"
echo } >> "%PS_SPACE_TEMP%"
echo # nginx: the routes carry the URL space, and this script keeps no copy of >> "%PS_SPACE_TEMP%"
echo # them: the generator lives in ONE place, NginxConfig.php in the secure >> "%PS_SPACE_TEMP%"
echo # folder, and item 12 prints what it writes. Apache needs nothing here. >> "%PS_SPACE_TEMP%"
echo Write-Host '' >> "%PS_SPACE_TEMP%"
echo Write-Host '  ! nginx: the routes carry the URL space. Run item 12 again and paste' >> "%PS_SPACE_TEMP%"
echo Write-Host '    what it prints over the routes in your server block.' >> "%PS_SPACE_TEMP%"
REM The routes cannot carry the ONE block that lives in the server block:
REM location @quicksite_project holds the URL prefix inside SCRIPT_FILENAME and
REM is pasted by hand, because it needs a fastcgi_pass only the operator knows.
REM Left stale, every /p/ request is handed an entry point that is not there.
echo Write-Host '  ! nginx: also update the block you pasted by hand.' >> "%PS_SPACE_TEMP%"
echo Write-Host '    location @quicksite_project must read:' >> "%PS_SPACE_TEMP%"
echo if ($newSpace) { Write-Host "      fastcgi_param SCRIPT_FILENAME `$document_root/$newSpace/p/index.php;" } else { Write-Host "      fastcgi_param SCRIPT_FILENAME `$document_root/p/index.php;" } >> "%PS_SPACE_TEMP%"
echo Write-Host '    Miss it and /p/ answers a bare File-not-found while /admin/ works.' >> "%PS_SPACE_TEMP%"
echo if ($newSpace) { Write-Host "  + Space set: $newSpace" } else { Write-Host '  + Space removed - serving from the root' } >> "%PS_SPACE_TEMP%"
echo exit 0 >> "%PS_SPACE_TEMP%"

powershell -NoProfile -ExecutionPolicy Bypass -File "%PS_SPACE_TEMP%" <nul
if errorlevel 1 (
    del "%PS_SPACE_TEMP%" 2>nul
    goto :eof
)
del "%PS_SPACE_TEMP%" 2>nul
set "PUBLIC_SPACE=!DESIRED_SPACE!"
goto :eof

REM ==========================================================
REM Item 4 - environment (production / development)
REM ==========================================================
:item_environment
call :read_state
echo.
echo Environment
echo.
echo   QuickSite fetches URLs from the server for you - data resolvers,
echo   API endpoint tests, OAuth back-channels, importing an asset by URL.
echo.
echo   production  those fetches may NOT reach loopback, private or
echo               cloud-metadata addresses. This is what a public or
echo               shared deployment must run as.
echo   development lifts the internal-address block, so a local author
echo               can call http://localhost:3000 or a LAN API. The
echo               http/https scheme rule and DNS pinning stay on.
echo.
echo   Currently: !ENV_LABEL!
echo.
echo   Only ever choose development on a machine you fully trust and
echo   that untrusted callers cannot reach.
echo.

REM Both answers are SPELLED OUT. A bare [y/N] makes the reader infer what N
REM means, and here it is not "no" - it is the other named mode. Getting that
REM backwards on a public server is the one mistake this item can cause.
set "ANSWER="
set /p "ANSWER=  Is this a local/dev install?  y = development, Enter = production: "

set "ENV_VALUE=production"
if /i "!ANSWER!"=="y" set "ENV_VALUE=development"
if /i "!ANSWER!"=="yes" set "ENV_VALUE=development"

if not exist "!CONFIG_DIR!" (
    echo   X Error: config folder not found: !CONFIG_DIR!
    goto :eof
)

REM Start from the .example so the live file keeps the full explanation of
REM what the setting does - the operator edits this file by hand later, and a
REM bare two-line array tells them nothing.
if not exist "!ENV_FILE!" (
    if exist "!CONFIG_DIR!\environment.php.example" (
        copy /y "!CONFIG_DIR!\environment.php.example" "!ENV_FILE!" >nul
    ) else (
        (
            echo ^<?php
            echo.
            echo return [
            echo     'environment' =^> 'production',
            echo ];
        ) > "!ENV_FILE!"
    )
)

set "PS_CFG_TEMP=%TEMP%\qs_setup_env.ps1"
echo $f = '!ENV_FILE!' > "%PS_CFG_TEMP%"
echo $v = '!ENV_VALUE!' >> "%PS_CFG_TEMP%"
echo $c = Get-Content $f -Raw -Encoding UTF8 >> "%PS_CFG_TEMP%"
REM The '>' inside the double-quoted regex needs NO caret — the quotes stop cmd
REM reading it as a redirect, and a caret it does not need lands in the .ps1 as
REM a literal '^', which turns the pattern into one that matches nothing. Only
REM the trailing '>>' here is a real redirect.
echo $c = $c -replace "'environment'\s*=>\s*'.*?'", ("'environment' => '" + $v + "'") >> "%PS_CFG_TEMP%"
echo [IO.File]::WriteAllText($f, $c, (New-Object System.Text.UTF8Encoding $false)) >> "%PS_CFG_TEMP%"
powershell -NoProfile -ExecutionPolicy Bypass -File "%PS_CFG_TEMP%" <nul >nul 2>&1
del "%PS_CFG_TEMP%" 2>nul

REM Verify rather than assume - report honestly if the file has been reshaped.
findstr /c:"'environment' => '!ENV_VALUE!'" "!ENV_FILE!" >nul 2>&1
if errorlevel 1 (
    echo   X Could not set the value automatically.
    echo     Edit this file by hand and set 'environment' =^> '!ENV_VALUE!':
    echo     !ENV_FILE!
    goto :eof
)
echo   + Environment: !ENV_VALUE!
if /i "!ENV_VALUE!"=="development" echo   ^^! Do not run a publicly reachable install this way.
echo.
echo   This is a server-side file, on purpose: there is no API that changes
echo   it, so a leaked credential cannot switch the install into development
echo   and re-open outbound access.
goto :eof

REM ==========================================================
REM Item 5 - self-registration
REM ==========================================================
:item_selfreg
call :read_state
echo.
echo Self-registration
echo.
echo   May visitors create their own accounts at /admin/register?
echo.
echo   off  accounts are created by you, from the panel. This is the
echo        default, and what a private install wants.
echo   on   anyone who can reach /admin/register can make an account,
echo        subject to the per-address and per-hour limits in accounts.php.
echo.
echo   Currently: !SELFREG_LABEL!
echo.
echo   Either way, the FIRST account is created from the first-run page
echo   using the setup key - self-registration never bootstraps an
echo   install.
echo.
call :say_own_users

REM Said before the question where registration is on already, after it where
REM this turns it on.
call :hosts_read
set "SAID=no"
if "!SELFREG_LABEL:~0,2!"=="on" (
    call :say_who_may_come
    if "!SAID!"=="yes" echo.
)

set "ANSWER="
set /p "ANSWER=  Allow visitors to create their own accounts? [y/N]: "

set "REG_VALUE=false"
if /i "!ANSWER!"=="y" set "REG_VALUE=true"
if /i "!ANSWER!"=="yes" set "REG_VALUE=true"

if not exist "!SECURE_DIR!" (
    echo   X Error: secure folder not found: !SECURE_DIR!
    goto :eof
)

REM accounts.php does not exist on a fresh clone: it is created holding this
REM one key, and every other key keeps the shipped value.
set "SW_KEY=register"
set "SW_VALUE=!REG_VALUE!"
call :setting_write

set "SI_KEY=register"
set "SI_FILE=!SETTINGS_FILE!"
call :setting_in
if not "!SI_VALUE!"=="!REG_VALUE!" (
    echo   X Could not set the value automatically.
    echo     Edit this file by hand and set 'register' =^> !REG_VALUE!:
    echo     !SETTINGS_FILE!
    goto :eof
)
if /i "!REG_VALUE!"=="true" (
    echo   + Self-registration: on
    echo   ^^! /admin/register is now open to anyone who can reach it.
    if "!SAID!"=="no" call :say_who_may_come
) else (
    echo   + Self-registration: off
)
goto :eof

REM ==========================================================
REM Item 8 - the command console
REM ==========================================================
REM ABSENT MEANS ALLOWED, so this item declines to write a file when the answer
REM is ON: the file exists only to say no.
REM
REM AND IT IS NOT A SECURITY CONTROL. Every command the console lists is
REM already reachable at /management/ by any caller whose role allows it - the
REM console runs them through the same permission check. Turning it off removes
REM reach and discoverability, not access. The prompt says so, because an
REM operator who reads this as "my users can no longer run commands" has been
REM misled.
:item_console
call :read_state
echo.
echo Command console
echo.
echo   Should the admin panel offer the raw command runner at
echo   /admin/command - a form for every command, and a page listing them?
echo.
echo   on   the default. Anyone signed in sees the Commands entry in the
echo        panel and can run any command their role allows.
echo   off  the page and its nav entry are gone. This is what a shared or
echo        hosted install wants: your users author sites through the
echo        visual editor, sitemap and media pages, and have no business
echo        holding a generic runner for the whole command surface.
echo.
echo   Currently: !CONSOLE_LABEL!
echo.
echo   ^^! This is NOT a security control. Every command stays reachable
echo     at /management/ to any caller whose role allows it, and the
echo     console checks the same permissions. Turning it off removes
echo     reach and discoverability, not access - do not skip a role
echo     review because of it. The History page stays either way.
echo.

set "ANSWER="
set /p "ANSWER=  Offer the command console on this installation? [Y/n]: "

REM Enter accepts the SHIPPED DEFAULT, which here is on.
set "CON_VALUE=true"
if /i "!ANSWER!"=="n" set "CON_VALUE=false"
if /i "!ANSWER!"=="no" set "CON_VALUE=false"

if not exist "!CONFIG_DIR!" (
    echo   X Error: config folder not found: !CONFIG_DIR!
    goto :eof
)

REM Accepting when no file exists LEAVES IT ABSENT - absent already means the
REM console is offered, and writing a file to say so would turn an install that
REM never opted out into one that opted in, which reads as a decision somebody
REM made.
if /i "!CON_VALUE!"=="true" (
    if not exist "!CONSOLE_FILE!" (
        echo.
        echo   + Console stays on - console.php left absent, which is what a
        echo     fresh install has.
        goto :eof
    )
)

REM console.php.example is the shipped documentation and is never edited: the
REM live file is a COPY with the value patched, so every explanatory comment
REM survives into the file the deployer will actually read later.
if not exist "!CONSOLE_FILE!" (
    if not exist "!CONFIG_DIR!\console.php.example" (
        echo   X Error: neither console.php nor console.php.example is present
        echo     !CONFIG_DIR!
        goto :eof
    )
    copy /y "!CONFIG_DIR!\console.php.example" "!CONSOLE_FILE!" >nul
)

set "PS_CON_TEMP=%TEMP%\qs_setup_console.ps1"
echo $f = '!CONSOLE_FILE!' > "%PS_CON_TEMP%"
echo $v = '!CON_VALUE!' >> "%PS_CON_TEMP%"
REM -Encoding UTF8 is load-bearing: without it Get-Content reads a UTF-8 file
REM through the system ANSI codepage and WriteAllText re-encodes the result,
REM which mangles every non-ASCII character in the file's own comments.
echo $c = Get-Content $f -Raw -Encoding UTF8 >> "%PS_CON_TEMP%"
echo $c = $c -replace "'allow_console'\s*=>\s*\w+", ("'allow_console' => " + $v) >> "%PS_CON_TEMP%"
echo [IO.File]::WriteAllText($f, $c, (New-Object System.Text.UTF8Encoding $false)) >> "%PS_CON_TEMP%"
powershell -NoProfile -ExecutionPolicy Bypass -File "%PS_CON_TEMP%" <nul >nul 2>&1
del "%PS_CON_TEMP%" 2>nul

findstr /c:"    'allow_console' => !CON_VALUE!," "!CONSOLE_FILE!" >nul 2>&1
if errorlevel 1 (
    echo   X Could not set the value automatically.
    echo     Edit this file by hand and set 'allow_console' =^> !CON_VALUE!:
    echo     !CONSOLE_FILE!
    goto :eof
)
if /i "!CON_VALUE!"=="false" (
    echo   + Command console: off
    echo     /admin/command no longer renders the runner and the nav entry
    echo     is gone. The commands themselves are unchanged.
) else (
    echo   + Command console: on
)
goto :eof

REM ==========================================================
REM Item 9 - the default language for new projects
REM ==========================================================
REM The language a NEW project starts in when nobody chooses one: createProject's
REM default, what the panel's New Project dialog preselects, and what an
REM imported archive that lists no language gets. A project that exists never
REM reads it.
REM
REM A free-text value, so Enter KEEPS what is there (items 1-3's rule), rather
REM than resetting to the shipped default the way the yes/no items do.
REM
REM ABSENT MEANS 'en', and choosing 'en' when no file exists LEAVES IT ABSENT -
REM item 8's rule: a file that says what the default already is would read as
REM a decision somebody made. A code that is not in the language list is
REM refused here and nothing is written: the engine would ignore it (and log
REM why) anyway.
:item_deflang
call :read_state
echo.
echo Default language for new projects
echo.
echo   The language a new project starts in when nobody chooses one. The
echo   admin panel's New Project dialog preselects it, and an imported
echo   project whose archive lists no language gets it. Projects that
echo   already exist keep their languages.
echo.
echo   Currently: !DEFLANG_LABEL!
echo.
echo   Type a code from this installation's language list, lowercase as the
echo   list writes it: en, fr, es, de, pt, zh, ja, fil... The list is
echo     !LANGLIST_FILE!
echo.

set "DL_ANSWER="
set /p "DL_ANSWER=  Language code (Enter keeps !DEFLANG_EFFECTIVE!): "
if defined DL_ANSWER set "DL_ANSWER=!DL_ANSWER: =!"
if not defined DL_ANSWER (
    echo   Unchanged.
    goto :eof
)

if not exist "!CONFIG_DIR!" (
    echo   X Error: config folder not found: !CONFIG_DIR!
    goto :eof
)

set "DL_CODE=!DL_ANSWER!"
call :deflang_listed
if errorlevel 1 (
    echo   X '!DL_ANSWER!' is not a code in this installation's language list.
    echo     Nothing was written.
    goto :eof
)

if "!DL_ANSWER!"=="en" if not exist "!DEFLANG_FILE!" (
    echo.
    echo   + Default language stays en - default-language.php left absent,
    echo     which is what a fresh install has.
    goto :eof
)

REM default-language.php.example is the shipped documentation and is never
REM edited: the live file is a COPY with the value patched, so every
REM explanatory comment survives into the file the operator will read later.
if not exist "!DEFLANG_FILE!" (
    if not exist "!CONFIG_DIR!\default-language.php.example" (
        echo   X Error: neither default-language.php nor default-language.php.example is present
        echo     !CONFIG_DIR!
        goto :eof
    )
    copy /y "!CONFIG_DIR!\default-language.php.example" "!DEFLANG_FILE!" >nul
)

REM Anchored to the start of a line ((?m)^), so a commented-out line in the
REM operator's own file is left alone. -Encoding UTF8 is load-bearing - see
REM item 8.
set "PS_DL_TEMP=%TEMP%\qs_setup_deflang.ps1"
echo $f = '!DEFLANG_FILE!' > "%PS_DL_TEMP%"
echo $v = '!DL_ANSWER!' >> "%PS_DL_TEMP%"
echo $c = Get-Content $f -Raw -Encoding UTF8 >> "%PS_DL_TEMP%"
echo $c = $c -replace "(?m)^( *)'default_language'\s*=>\s*'[^']*',", ('$1' + "'default_language' => '" + $v + "',") >> "%PS_DL_TEMP%"
echo [IO.File]::WriteAllText($f, $c, (New-Object System.Text.UTF8Encoding $false)) >> "%PS_DL_TEMP%"
powershell -NoProfile -ExecutionPolicy Bypass -File "%PS_DL_TEMP%" <nul >nul 2>&1
del "%PS_DL_TEMP%" 2>nul

call :read_state
if not "!DEFLANG_EFFECTIVE!"=="!DL_ANSWER!" (
    echo   X Could not set the value automatically.
    echo     Edit this file by hand and set 'default_language' =^> '!DL_ANSWER!':
    echo     !DEFLANG_FILE!
    goto :eof
)
echo   + Default language for new projects: !DL_ANSWER!
echo     Only projects created from now on start in it.
goto :eof

REM ==========================================================
REM Item 10 - idle sign-out
REM ==========================================================
REM How long a session may go unused before the panel signs it out: the key
REM session_idle_minutes of accounts.php, in minutes. A free-text value, so
REM Enter KEEPS what is there (item 9's rule). The answer is a number and m, h
REM or d, from 5 minutes to 30 days - the range the engine accepts - and
REM written as minutes.
REM
REM ABSENT MEANS THE SHIPPED VALUE, and choosing that value when accounts.php
REM does not set the key LEAVES IT UNSET (item 9's rule). Otherwise the key's
REM line is written as item 5 writes its own.
:item_idle
call :read_state
echo.
echo Idle sign-out
echo.
echo   How long the admin panel may go unused before it signs you out. A session
echo   survives a browser restart, never this limit.
echo.
echo   Currently: !IDLE_LABEL!
echo.
call :say_own_users
set /a IW_SECS=IDLE_EFFECTIVE * 60
call :idle_words

set "ID_ANSWER="
set /p "ID_ANSWER=  Sign out after how long without using the panel? A number and m, h or d (Enter keeps !IDLE_WORDS!): "
if defined ID_ANSWER set "ID_ANSWER=!ID_ANSWER: =!"
if not defined ID_ANSWER (
    echo   Unchanged.
    goto :eof
)

REM One to four digits, then m, h or d, in either case. The answer is written to
REM a file and matched there, never passed on a command line: an & typed at the
REM prompt would run (item 9's reader says the same).
set "ID_TMP=%TEMP%\qs_setup_idle.txt"
> "!ID_TMP!" echo(!ID_ANSWER!
findstr /r /x /i /c:"[0123456789][0123456789]*[mhd]" "!ID_TMP!" >nul 2>&1
set "ID_SHAPE=!errorlevel!"
del "!ID_TMP!" 2>nul
set "ID_NUM=!ID_ANSWER:~0,-1!"
if "!ID_SHAPE!"=="0" if not "!ID_NUM:~4!"=="" set "ID_SHAPE=1"
if not "!ID_SHAPE!"=="0" (
    echo   X '!ID_ANSWER!' is not a number followed by m, h or d.
    echo     Nothing was written.
    goto :eof
)
REM A leading zero would make set /a read the number as octal.
:idle_strip
if "!ID_NUM:~0,1!"=="0" if not "!ID_NUM!"=="0" (
    set "ID_NUM=!ID_NUM:~1!"
    goto :idle_strip
)
set "ID_UNIT=!ID_ANSWER:~-1!"
set "ID_MULT=1"
if /i "!ID_UNIT!"=="h" set "ID_MULT=60"
if /i "!ID_UNIT!"=="d" set "ID_MULT=1440"
set /a ID_MINS=ID_NUM * ID_MULT

if !ID_MINS! LSS 5 (
    echo   X The shortest idle sign-out is 5 minutes.
    echo     Nothing was written.
    goto :eof
)
if !ID_MINS! GTR 43200 (
    echo   X The longest idle sign-out is 30 days.
    echo     Nothing was written.
    goto :eof
)

if not exist "!SECURE_DIR!" (
    echo   X Error: secure folder not found: !SECURE_DIR!
    goto :eof
)

if not defined IDLE_SET if "!ID_MINS!"=="!IDLE_EFFECTIVE!" (
    set /a IW_SECS=ID_MINS * 60
    call :idle_words
    echo.
    echo   + Idle sign-out stays !IDLE_WORDS! - the shipped value; accounts.php
    echo     left without the key, which is what a fresh install has.
    goto :eof
)

set "SW_KEY=session_idle_minutes"
set "SW_VALUE=!ID_MINS!"
call :setting_write

call :read_state
if not "!IDLE_SET!"=="!ID_MINS!" (
    echo   X Could not set the value automatically.
    echo     Edit this file by hand and set 'session_idle_minutes' =^> !ID_MINS!:
    echo     !SETTINGS_FILE!
    goto :eof
)
set /a IW_SECS=ID_MINS * 60
call :idle_words
echo   + Idle sign-out: !IDLE_WORDS!
echo     Every session follows it from its next request.
goto :eof

REM ==========================================================
REM Item 11 - the Embed Security page
REM ==========================================================
REM The page shows the installation's embed policy (embed-policy.json),
REM read-only: no author can change it from the panel, so a deployer may decide
REM nobody needs to see it. ABSENT MEANS SHOWN, so this item declines to write a
REM file when the answer is "show": the file exists only to say no.
REM
REM AND IT IS NOT A SECURITY CONTROL. Hiding the page removes a page, not a
REM rule: the policy stays in force, and every command stays reachable at
REM /management/ to any caller whose role allows it.
:item_embed
call :read_state
echo.
echo Embed Security page
echo.
echo   Should the admin panel show the Embed Security page at
echo   /admin/embed-security - a read-only view of the embed policy, the
echo   sandbox the installation puts around iframes embedded in a page?
echo.
echo   show  the default. The page is in the panel's Settings menu, for
echo         the advanced mode.
echo   hide  the page leaves the menu and says it was turned off. Nobody
echo         can change the policy from the panel anyway: you set it in
echo         embed-policy.json.
echo.
echo   Currently: !EMBED_LABEL!
echo.
echo   ^^! This is NOT a security control. The embed policy stays in
echo     force either way, and every command stays reachable at
echo     /management/ to any caller whose role allows it.
echo.

set "ANSWER="
set /p "ANSWER=  Show the Embed Security page on this installation? [Y/n]: "

REM Enter accepts the SHIPPED DEFAULT, which here is show.
set "EMB_VALUE=true"
if /i "!ANSWER!"=="n" set "EMB_VALUE=false"
if /i "!ANSWER!"=="no" set "EMB_VALUE=false"

if not exist "!CONFIG_DIR!" (
    echo   X Error: config folder not found: !CONFIG_DIR!
    goto :eof
)

REM Accepting when no file exists LEAVES IT ABSENT, as item 8 does: absent
REM already means shown.
if /i "!EMB_VALUE!"=="true" (
    if not exist "!EMBED_FILE!" (
        echo.
        echo   + Embed Security stays shown - embed-security.php left absent,
        echo     which is what a fresh install has.
        goto :eof
    )
)

REM The .example is the shipped documentation and is never edited: the live
REM file is a COPY with the value patched.
if not exist "!EMBED_FILE!" (
    if not exist "!CONFIG_DIR!\embed-security.php.example" (
        echo   X Error: neither embed-security.php nor embed-security.php.example is present
        echo     !CONFIG_DIR!
        goto :eof
    )
    copy /y "!CONFIG_DIR!\embed-security.php.example" "!EMBED_FILE!" >nul
)

set "PS_EMB_TEMP=%TEMP%\qs_setup_embed.ps1"
echo $f = '!EMBED_FILE!' > "%PS_EMB_TEMP%"
echo $v = '!EMB_VALUE!' >> "%PS_EMB_TEMP%"
REM -Encoding UTF8 is load-bearing, as in item 8.
echo $c = Get-Content $f -Raw -Encoding UTF8 >> "%PS_EMB_TEMP%"
echo $c = $c -replace "'show_embed_security'\s*=>\s*\w+", ("'show_embed_security' => " + $v) >> "%PS_EMB_TEMP%"
echo [IO.File]::WriteAllText($f, $c, (New-Object System.Text.UTF8Encoding $false)) >> "%PS_EMB_TEMP%"
powershell -NoProfile -ExecutionPolicy Bypass -File "%PS_EMB_TEMP%" <nul >nul 2>&1
del "%PS_EMB_TEMP%" 2>nul

findstr /c:"    'show_embed_security' => !EMB_VALUE!," "!EMBED_FILE!" >nul 2>&1
if errorlevel 1 (
    echo   X Could not set the value automatically.
    echo     Edit this file by hand and set 'show_embed_security' =^> !EMB_VALUE!:
    echo     !EMBED_FILE!
    goto :eof
)
if /i "!EMB_VALUE!"=="false" (
    echo   + Embed Security page: hidden
    echo     It is no longer in the menu, and says it was turned off. The
    echo     embed policy is unchanged.
) else (
    echo   + Embed Security page: shown
)
goto :eof

REM ==========================================================
REM Item 6 - show my setup key
REM ==========================================================
:item_token
call :read_state
echo.
echo Setup key
echo.
echo   QuickSite ships no default password. The first account is created
echo   in the browser, and what proves you are the person who installed
echo   this - rather than a passer-by who found the address - is being
echo   able to read a file on the server. That file holds the key.
echo.

if exist "!KEY_FILE!" goto :key_read

REM THE ORDERING THAT SURPRISES PEOPLE. The key is written by the engine when
REM the first-run page is opened, not by this script, and removed when the
REM first account is made. No file means one of the two, and printing an empty
REM value here would look like a broken install.
echo   There is no setup key on disk. That means one of two things:
echo.
echo   - The first-run page has not been opened yet. The key is written
echo     the first time the admin panel is opened in a browser while no
echo     account exists. Do this, in this order:
echo.
echo       1. Point your vhost DocumentRoot at !PUBLIC_FOLDER_NAME!\ and
echo          restart your web server.
if "!PUBLIC_SPACE!"=="" (
    echo       2. Open http://your-domain/admin/ in a browser.
) else (
    echo       2. Open http://your-domain/!PUBLIC_SPACE!/admin/ in a browser.
)
echo          Leave the page open - it is the form you will fill in.
echo       3. Come back here and choose this item again.
echo.
echo   - The first account exists already. The key is removed the moment
echo     it is created, and the first-run page is gone for good. Sign in
echo     at /admin/ instead.
echo.
echo   Expected location of the key:
echo     !KEY_FILE!
echo.
echo   Lost the password? There is no reset from here. Delete
echo   !ACCOUNTS_FILE!
echo   and the installation asks for a first account again - every
echo   account goes with it.
goto :eof

REM A key is one line of 64 characters, each 0-9 or a-f. The line is checked
REM from a file, never passed on a command line, as deflang_listed does; the
REM letters are spelled out because findstr's [a-f] also matches capitals.
:key_read
set "KEY="
for /f "usebackq delims=" %%a in ("!KEY_FILE!") do if not defined KEY set "KEY=%%a"
if defined KEY set "KEY=!KEY: =!"
set "KEY_SHAPE=1"
if defined KEY if not "!KEY:~63!"=="" if "!KEY:~64!"=="" (
    set "KEY_TMP=%TEMP%\qs_setup_key.txt"
    > "!KEY_TMP!" echo(!KEY!
    findstr /r /x /c:"[0123456789abcdef]*" "!KEY_TMP!" >nul 2>&1
    set "KEY_SHAPE=!errorlevel!"
    del "!KEY_TMP!" 2>nul
)
if not "!KEY_SHAPE!"=="0" goto :key_not_a_key

echo   Your setup key:
echo.
echo     !KEY!
echo.
echo   Paste it into the first-run form at /admin/. It is used once and
echo   removed the moment your account is created.
goto :eof

:key_not_a_key
echo   The key file does not hold a key.
echo.
echo   A key is one line of 64 characters, each 0-9 or a-f. Delete the
echo   file and open the first-run page again to have a new one written:
echo.
echo     !KEY_FILE!
goto :eof

REM ==========================================================
REM Helper: update a define() constant in init.php
REM Usage: call :update_init_constant "file.php" "CONSTANT_NAME" "new_value"
REM
REM Every powershell call in this file runs with <nul on stdin. PowerShell
REM inherits the console handle and DRAINS it, so without that a helper
REM invoked mid-item swallows the operator's next keystroke and the menu
REM answers a question nobody asked.
REM ==========================================================
:update_init_constant
set "UIC_FILE=%~1"
set "UIC_NAME=%~2"
set "UIC_VALUE=%~3"

set "PS_TEMP=%TEMP%\qs_setup_const.ps1"
echo $f = '%UIC_FILE%' > "%PS_TEMP%"
echo $n = '%UIC_NAME%' >> "%PS_TEMP%"
echo $v = '%UIC_VALUE%' >> "%PS_TEMP%"
echo $c = Get-Content $f -Raw -Encoding UTF8 >> "%PS_TEMP%"
echo $c = $c -replace "define\('$n',\s*'.*?'\)", "define('$n', '$v')" >> "%PS_TEMP%"
echo [IO.File]::WriteAllText($f, $c, (New-Object System.Text.UTF8Encoding $false)) >> "%PS_TEMP%"

powershell -NoProfile -ExecutionPolicy Bypass -File "%PS_TEMP%" <nul 2>nul
if errorlevel 1 (
    echo   ? Could not update %UIC_NAME% in init.php - edit manually
) else (
    echo   + Updated %UIC_NAME% in init.php
)
del "%PS_TEMP%" 2>nul
goto :eof
