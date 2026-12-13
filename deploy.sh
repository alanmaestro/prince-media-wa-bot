#!/bin/sh
# Запускается хостингом после каждой заливки (Plesk → Git → действия после развертывания).
# Проверяет синтаксис, ставит библиотеки, гоняет тесты. Журнал: data/deploy.log (виден на странице настройки).
cd "$(dirname "$0")" || exit 1
mkdir -p data
LOG=data/deploy.log
{
  echo "=== заливка $(date '+%Y-%m-%d %H:%M:%S')"
  PHP=""
  for p in /opt/plesk/php/8.4/bin/php /opt/plesk/php/8.3/bin/php /opt/plesk/php/8.2/bin/php /usr/bin/php php; do
    if command -v "$p" >/dev/null 2>&1; then PHP="$p"; break; fi
  done
  echo "php: $PHP ($($PHP -r 'echo PHP_VERSION;'))"
  echo "модули: $($PHP -m | grep -iE '^(curl|pdo_sqlite|mbstring|json|openssl)$' | tr '\n' ' ')"

  echo "--- синтаксис"
  for f in src/*.php public/*.php tests/*.php; do
    $PHP -l "$f" 2>&1 | grep -v '^No syntax errors'
  done

  echo "--- библиотеки"
  if [ ! -f composer.phar ]; then
    $PHP -r "copy('https://getcomposer.org/download/latest-stable/composer.phar', 'composer.phar');"
  fi
  COMPOSER_HOME="$PWD/data/.composer" $PHP composer.phar install --no-dev --no-interaction --no-progress --optimize-autoloader 2>&1 | tail -8

  echo "--- тесты"
  if command -v timeout >/dev/null 2>&1; then
    timeout 240 $PHP tests/run.php 2>&1 | tail -70
  else
    $PHP tests/run.php 2>&1 | tail -70
  fi
  echo "=== конец"
} > "$LOG" 2>&1
