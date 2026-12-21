#!/bin/bash
# Suíte em paralelo (~2 min): MySQL temporário na porta 33990, com uma cópia do projeto e um
# banco por teste. Não usa o banco farm3d_teste. Uso: bash tests/rodar_paralelo.sh [filtro]
SRC="$(cd "$(dirname "$0")/.." && pwd)"; F="${1:-}"; W="$(mktemp -d)/par"; B="/c/Program Files/MySQL/MySQL Server 8.0/bin"; P=33990
mkdir -p "$W/base"; WW=$(cygpath -m "$W")
"$B/mysqld.exe" --no-defaults --initialize-insecure --lower-case-table-names=1 --datadir="$WW/dados" > "$W/init.log" 2>&1 || { tail -5 "$W/init.log"; exit 1; }
"$B/mysqld.exe" --no-defaults --datadir="$WW/dados" --port=$P --bind-address=127.0.0.1 --mysqlx=0 --lower-case-table-names=1 \
  --innodb-flush-log-at-trx-commit=0 --innodb-doublewrite=0 --innodb-file-per-table=0 --innodb-redo-log-capacity=512M --performance-schema=0 --skip-log-bin --innodb-buffer-pool-size=256M --max-connections=100 > "$W/mysqld.log" 2>&1 &
unset MYSQL_PWD
ADM=("$B/mysql.exe" --no-defaults -h 127.0.0.1 -P $P -u root)
for i in $(seq 60); do "${ADM[@]}" -e "SELECT 1" >/dev/null 2>&1 && break; sleep 0.5; done
(cd "$SRC" && tar cf - --exclude=.git --exclude=config_teste.local.php --exclude=config.local.php .) | tar xf - -C "$W/base"
um() { t=$1; n=$(basename "$t" .php); D="$W/$n"; cp -r "$W/base" "$D"; db="${n%_test}_teste"
  "$B/mysql.exe" --no-defaults -h 127.0.0.1 -P $P -u root -e "CREATE DATABASE $db CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
  printf "<?php\ndefine('DB_TESTE_HOST','127.0.0.1;port=$P');define('DB_TESTE_NAME','$db');define('DB_TESTE_USER','root');define('DB_TESTE_PASS','');\n" > "$D/tests/config_teste.local.php"
  s=$SECONDS; (cd "$D" && timeout 400 php "tests/$n.php") > "$W/$n.txt" 2>&1; c=$?
  if [ $c = 0 ] && grep -q '^OK' "$W/$n.txt"; then echo "✓ $n $((SECONDS-s))s"; else touch "$W/FALHOU"; echo "✗ $n $((SECONDS-s))s"; tail -15 "$W/$n.txt"; fi; }
export -f um; export W P B
ls "$W"/base/tests/*"$F"*_test.php | awk '{r=($0 ~ /cores_guiado|producao_test|receitas_|reservas_|filamento_test|estoque_base|migracao_020/)?0:1; print r, $0}' | sort -k1,1n | cut -d' ' -f2- | xargs -P 7 -I{} bash -c 'um "$1"' _ {}
"$B/mysqladmin.exe" --no-defaults -h 127.0.0.1 -P $P -u root shutdown
wait; echo "FIM $(ls "$W"/base/tests/*"$F"*_test.php | wc -l) testes em ${SECONDS}s"
[ ! -e "$W/FALHOU" ] || { echo "FALHOU (saídas em $W)"; exit 1; }
rm -rf "$(dirname "$W")"; echo OK
