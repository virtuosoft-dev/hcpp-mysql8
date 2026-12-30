<?php
/**
 * HestiaCP Pluginable plugin: MySQL 8 side-by-side with MariaDB.
 *
 * MySQL 8 runs as an isolated systemd unit (mysql8.service) on 127.0.0.1:3307
 * and is registered with Hestia as a second "mysql" database host
 * (mysql8.local:3307). Every v-* command already handles multiple mysql hosts
 * and reads the port from /usr/local/hestia/conf/mysql.conf, so this plugin
 * only has to make the UI tell the two servers apart.
 */

if (class_exists('Mysql8')) {
    return;
}

class Mysql8 {
    const SYSTEMD_SERVICE = 'mysql8.service';
    const DEFAULT_HOST    = 'mysql8.local';
    const CONF_FILE       = '/usr/local/hestia/conf/mysql.conf';

    private static $hostInfo = null;

    public function __construct() {
        global $hcpp;
        $hcpp->mysql8 = $this;

        $hcpp->add_action('hcpp_list_db_xpath', [$this, 'hcpp_list_db_xpath']);
        $hcpp->add_action('hcpp_add_db_xpath', [$this, 'hcpp_add_db_xpath']);
        $hcpp->add_action('hcpp_edit_db_xpath', [$this, 'hcpp_edit_db_xpath']);
        $hcpp->add_action('hcpp_list_services_xpath', [$this, 'hcpp_list_services_xpath']);
        $hcpp->add_action('hcpp_edit_server_xpath', [$this, 'hcpp_edit_server_xpath']);

        // Rewrite the UI-only type "mysql8" into the native type "mysql" + host.
        $hcpp->add_action('v_add_database', [$this, 'v_add_database']);

        // Show MySQL 8 on the Server screen services table.
        $hcpp->add_action('v_list_sys_services_output', [$this, 'v_list_sys_services_output']);
    }

    /* ------------------------------------------------------------------ *
     * Helpers
     * ------------------------------------------------------------------ */

    /**
     * Find the MySQL 8 host registered in mysql.conf: the mysql host entry
     * whose PORT is not the default 3306. Falls back to DEFAULT_HOST.
     *
     * @return array{host:string,port:int}
     */
    public static function get_host_info() {
        if (self::$hostInfo !== null) {
            return self::$hostInfo;
        }
        $info = ['host' => self::DEFAULT_HOST, 'port' => 3307];
        $lines = @file(self::CONF_FILE, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if (is_array($lines)) {
            foreach ($lines as $line) {
                if (!preg_match("/HOST='([^']+)'/", $line, $m)) {
                    continue;
                }
                $port = 3306;
                if (preg_match("/PORT='(\\d+)'/", $line, $p)) {
                    $port = (int) $p[1];
                }
                if ($port !== 3306) {
                    $info = ['host' => $m[1], 'port' => $port];
                    break;
                }
            }
        }
        self::$hostInfo = $info;
        return $info;
    }

    public static function get_host() {
        $info = self::get_host_info();
        return $info['host'];
    }

    private static function service_state() {
        $state = trim((string) @shell_exec('systemctl is-active ' . self::SYSTEMD_SERVICE . ' 2>/dev/null'));
        return $state === 'active' ? 'running' : 'stopped';
    }

    /**
     * Replace the visible text of an element while keeping its child
     * elements (e.g. a hidden mobile <span> or an <i> icon).
     */
    private static function set_trailing_text(DOMElement $el, $text) {
        $last = null;
        foreach ($el->childNodes as $child) {
            if ($child->nodeType === XML_TEXT_NODE) {
                $last = $child;
            }
        }
        if ($last !== null) {
            $last->nodeValue = $text;
        } else {
            $el->appendChild($el->ownerDocument->createTextNode($text));
        }
    }

    /**
     * Build an anchor node from an HTML string.
     */
    private static function html_to_node(DOMDocument $doc, $html) {
        $tmp = new DOMDocument();
        libxml_use_internal_errors(true);
        $tmp->loadHTML('<?xml encoding="utf-8" ?><div>' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
        libxml_clear_errors();
        $node = null;
        foreach ($tmp->documentElement->childNodes as $child) {
            if ($child->nodeType === XML_ELEMENT_NODE) {
                $node = $doc->importNode($child, true);
                break;
            }
        }
        return $node;
    }

    /* ------------------------------------------------------------------ *
     * Database list: Type column + phpMyAdmin toolbar buttons
     * ------------------------------------------------------------------ */

    public function hcpp_list_db_xpath($xpath) {
        $doc = $xpath->document;
        $host8 = self::get_host();

        // Toolbar: relabel the existing phpMyAdmin button, then add ours.
        $buttons = $xpath->query("//div[contains(@class,'toolbar')]//a[contains(normalize-space(.),'phpMyAdmin')]");
        if ($buttons->length > 0) {
            $maria = $buttons->item(0);
            $class = $maria->getAttribute('class');
            self::set_trailing_text($maria, 'phpMyAdmin (MariaDB)');

            $already = $xpath->query("//div[contains(@class,'toolbar')]//a[contains(normalize-space(.),'phpMyAdmin (MySQL8)')]");
            if ($already->length === 0) {
                $link = '/phpmyadmin/?server=2';
                if (isset($_SESSION['DB_PMA_ALIAS']) && $_SESSION['DB_PMA_ALIAS']) {
                    $link = '/' . trim($_SESSION['DB_PMA_ALIAS'], '/') . '/?server=2';
                }
                $new = self::html_to_node(
                    $doc,
                    '<a class="' . htmlspecialchars($class, ENT_QUOTES) . '" href="' . htmlspecialchars($link, ENT_QUOTES) . '" target="_blank">'
                    . '<i class="fas fa-database icon-purple"></i>phpMyAdmin (MySQL8)</a>'
                );
                if ($new !== null) {
                    $maria->parentNode->insertBefore($new, $maria->nextSibling);
                }
            }
        }

        // Rows: relabel the Type cell per database host.
        $rows = $xpath->query("//div[contains(@class,'units-table-row') and @data-sort-server]");
        foreach ($rows as $row) {
            // Hestia's tohtml() encodes dots as &period; in this attribute, so
            // decode before comparing the host with mysql.conf's host name.
            $rowHost = html_entity_decode((string) $row->getAttribute('data-sort-server'), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $rowHost = strtolower(trim($rowHost));
            $compareHost8 = strtolower(trim($host8));
            $cells = $xpath->query(".//div[contains(@class,'units-table-cell')]", $row);
            foreach ($cells as $cell) {
                // The Type cell has a mobile-only span reading "Type:".
                $isType = false;
                foreach ($xpath->query('.//span', $cell) as $span) {
                    if (stripos(trim($span->textContent), 'Type') === 0) {
                        $isType = true;
                        break;
                    }
                }
                if (!$isType) {
                    continue;
                }
                $label = null;
                if ($rowHost === $compareHost8) {
                    $label = 'MySQL8';
                } elseif (stripos(trim($cell->textContent), 'mysql') !== false) {
                    $label = 'MariaDB';
                }
                if ($label !== null) {
                    self::set_trailing_text($cell, $label);
                }
                break;
            }
        }

        return $xpath;
    }

    /* ------------------------------------------------------------------ *
     * Add Database: Type dropdown offers MariaDB / MySQL 8 / PostgreSQL
     * ------------------------------------------------------------------ */

    public function hcpp_add_db_xpath($xpath) {
        $doc = $xpath->document;
        $host8 = self::get_host();

        $selects = $xpath->query("//select[@id='v_type']");
        if ($selects->length === 0) {
            return $xpath;
        }
        $typeSelect = $selects->item(0);
        $values = [];
        foreach ($xpath->query('.//option', $typeSelect) as $opt) {
            $values[] = $opt->getAttribute('value');
        }
        if (!in_array('mysql', $values, true)) {
            return $xpath;
        }

        // Rebuild the options.
        while ($typeSelect->firstChild) {
            $typeSelect->removeChild($typeSelect->firstChild);
        }
        $choice = empty($_POST['v_type']) ? 'mysql' : $_POST['v_type'];
        $opts = [
            'mysql'  => 'MariaDB',
            'mysql8' => 'MySQL 8',
        ];
        if (in_array('pgsql', $values, true)) {
            $opts['pgsql'] = 'PostgreSQL';
        }
        foreach ($opts as $value => $label) {
            $o = $doc->createElement('option');
            $o->setAttribute('value', $value);
            if ($value === $choice) {
                $o->setAttribute('selected', 'selected');
            }
            $o->appendChild($doc->createTextNode($label));
            $typeSelect->appendChild($o);
        }

        // Relabel the Host options and make sure the MySQL 8 host is listed.
        $hostSelect = null;
        $hosts = $xpath->query("//select[@id='v_host']");
        if ($hosts->length > 0) {
            $hostSelect = $hosts->item(0);
            $found = false;
            $mariaOpt = null;
            foreach ($xpath->query('.//option', $hostSelect) as $opt) {
                $v = $opt->getAttribute('value');
                if ($v === $host8) {
                    $found = true;
                    $opt->nodeValue = 'MySQL 8 (' . $host8 . ':3307)';
                } elseif ($mariaOpt === null) {
                    $mariaOpt = $opt;
                    $opt->nodeValue = 'MariaDB (' . $v . ':3306)';
                }
            }
            if (!$found) {
                $o = $doc->createElement('option');
                $o->setAttribute('value', $host8);
                $o->appendChild($doc->createTextNode('MySQL 8 (' . $host8 . ':3307)'));
                $hostSelect->appendChild($o);
            }
        }

        if ($hostSelect !== null) {
            $js = "(function(){"
                . "var t=document.getElementById('v_type'),h=document.getElementById('v_host');"
                . "if(!t||!h)return;"
                . "var m8=" . json_encode($host8) . ";"
                . "function sync(){"
                . "if(t.value==='mysql8'){h.value=m8;}"
                . "else if(t.value==='mysql'){"
                . "for(var i=0;i<h.options.length;i++){if(h.options[i].value!==m8){h.value=h.options[i].value;break;}}"
                . "}}"
                . "t.addEventListener('change',sync);"
                . "var f=t.form;if(f){f.addEventListener('submit',sync);}"
                . "sync();"
                . "})();";
            $script = $doc->createElement('script');
            $script->setAttribute('type', 'text/javascript');
            $script->appendChild($doc->createTextNode($js));
            $hostSelect->parentNode->appendChild($script);
        }

        return $xpath;
    }

    /* ------------------------------------------------------------------ *
     * Edit Database: show MariaDB / MySQL 8 instead of "mysql"
     * ------------------------------------------------------------------ */

    public function hcpp_edit_db_xpath($xpath) {
        $host8 = self::get_host();
        $types = $xpath->query("//input[@id='v_type']");
        $hosts = $xpath->query("//input[@id='v_host']");
        if ($types->length === 0) {
            return $xpath;
        }
        $type = $types->item(0);
        $value = trim($type->getAttribute('value'));
        if ($value !== 'mysql') {
            return $xpath;
        }
        $host = $hosts->length > 0 ? trim($hosts->item(0)->getAttribute('value')) : '';
        $type->setAttribute('value', $host === $host8 ? 'MySQL 8' : 'MariaDB');
        return $xpath;
    }

    /**
     * Server screen services table: there is no /edit/server/mysql8/ page,
     * so drop the edit link (row name link and pencil action) for our row.
     */
    public function hcpp_list_services_xpath($xpath) {
        $rows = $xpath->query("//div[contains(@class,'units-table-row') and @data-sort-name='mysql8']");
        foreach ($rows as $row) {
            // Name cell: replace the <a href="/edit/server/mysql8/"> with plain text.
            $links = $xpath->query(".//a[contains(@href,'/edit/server/mysql8')]", $row);
            foreach ($links as $a) {
                if ($a->parentNode === null) {
                    continue;
                }
                $isNameLink = ($a->parentNode->getAttribute('class') === 'units-table-cell units-table-heading-cell u-text-bold');
                if ($isNameLink) {
                    $a->parentNode->replaceChild($a->ownerDocument->createTextNode($a->textContent), $a);
                } else {
                    // Action button (pencil): remove its whole <li>.
                    $li = $a;
                    while ($li->parentNode !== null && $li->nodeName !== 'li') {
                        $li = $li->parentNode;
                    }
                    if ($li->nodeName === 'li' && $li->parentNode !== null) {
                        $li->parentNode->removeChild($li);
                    }
                }
            }
        }
        return $xpath;
    }

    /**
     * Server -> Configure -> DB: relabel the host dropdown labels so the
     * two mysql servers are not both just "yes".
     */
    public function hcpp_edit_server_xpath($xpath) {
        return $xpath;
    }

    /* ------------------------------------------------------------------ *
     * Command hooks
     * ------------------------------------------------------------------ */

    /**
     * Pre-filter for v-add-database: rewrite the UI-only type "mysql8"
     * (args: user database dbuser dbfilepassword type host charset) to the
     * native type mysql + the MySQL 8 host.
     */
    public function v_add_database($args) {
        if (is_array($args) && isset($args[4]) && $args[4] === 'mysql8') {
            $args[4] = 'mysql';
            if (empty($args[5]) || $args[5] === 'mysql8') {
                $args[5] = self::get_host();
            }
        }
        return $args;
    }

    /**
     * Append MySQL 8 to v-list-sys-services so it shows on the Server page.
     */
    public function v_list_sys_services_output($output) {
        if (is_array($output)) {
            $output = implode("\n", $output);
        }
        $state = self::service_state();
        $entry = [
            'SYSTEM' => 'database server',
            'STATE'  => $state,
            'CPU'    => '0',
            'MEM'    => '0',
            'RTIME'  => '0',
        ];

        $trimmed = ltrim((string) $output);
        if ($trimmed !== '' && $trimmed[0] === '{') {
            $json = json_decode($output, true);
            if (is_array($json)) {
                $json['mysql8'] = $entry;
                return json_encode($json, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
            }
        }

        // Shell table from v-list-sys-services shell
        if (preg_match('/^NAME\s+STATE\b/m', $output)) {
            $line = sprintf("mysql8 %s 0 0\n", $state);
            return rtrim($output, "\n") . "\n" . rtrim($line, "\n") . "\n";
        }

        // Plain list: one service name per line
        if ($trimmed !== '' && strpos($trimmed, 'NAME') === false && strpos($trimmed, 'mysql') === false) {
            return rtrim($output, "\n") . "\nmysql8\n";
        }
        return $output;
    }
}
