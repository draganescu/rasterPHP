<?php
// ##Projects: creating, updating and upgrading Raster sites
//
// A Raster project is the framework plus one or more app folders:
//
//   system/  bin/raster  index.php  .htaccess  AGENTS.md    the framework
//   application/  (or any folder with a config/ inside)     your app
//   media/  CLAUDE.md  .mcp.json                            yours too
//
// `raster update` replaces the framework files and nothing else. Anything
// you need to change in the framework goes in your app instead: a
// `the_<model>` class, `config/the_*.php`, or `the_<core file>.php`
// (see AGENTS.md, Extending). Files the framework installed are recorded
// in system/checksums.json, so an update can tell when one was edited.
//
// `raster upgrade` then brings each app up to the framework's version with
// the steps in system/upgrades/<version>.php. Every step checks whether it
// is needed first, so running it twice is harmless.
class raster_project
{
	const REPO = 'draganescu/rasterPHP';

	// the framework's files and folders, relative to the project root
	static $owned = array('system', 'bin/raster', 'index.php', '.htaccess', 'AGENTS.md');

	// ##Versions

	static function version($root) {
		$file = $root.'/system/VERSION';
		return is_file($file) ? trim(file_get_contents($file)) : '1.0.0';
	}

	// the version an app was last upgraded to, or null when it has no
	// config/raster-version (an app made by hand). `raster upgrade` takes such
	// an app as current: it writes today's version and runs no old steps. An
	// app from Raster 1.x says so with 1.0.0 in that file.
	static function app_version($app_dir) {
		$file = $app_dir.'/config/raster-version';
		return is_file($file) ? trim(file_get_contents($file)) : null;
	}

	static function set_app_version($app_dir, $version) {
		return @file_put_contents($app_dir.'/config/raster-version', $version."\n") !== false;
	}

	// an app folder is one of apps(): a top-level folder with a config/
	// inside that isn't the framework's; `raster upgrade` refuses anything
	// else (a misspelled RASTER_APP, system/) rather than say it upgraded it
	static function is_app($root, $app) {
		return in_array($app, self::apps($root), true);
	}

	// app folders: top-level folders with a config/ inside
	static function apps($root) {
		require_once dirname(__DIR__).'/private_paths.php';
		return private_paths::apps($root);
	}

	// ##Framework files

	// every framework file, relative to the root
	static function files($root) {
		$files = array();
		foreach (self::$owned as $path) {
			$full = $root.'/'.$path;
			if (is_file($full)) {
				$files[] = $path;
			} elseif (is_dir($full)) {
				$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($full, FilesystemIterator::SKIP_DOTS));
				foreach ($iterator as $file) {
					if (!$file->isFile()) continue;
					$relative = substr($file->getPathname(), strlen($root) + 1);
					if ($relative === 'system/checksums.json') continue;
					$files[] = $relative;
				}
			}
		}
		sort($files);
		return $files;
	}

	static function checksums($root) {
		$sums = array();
		foreach (self::files($root) as $file) $sums[$file] = sha1_file($root.'/'.$file);
		return $sums;
	}

	// remembers the framework files as installed
	static function record($root) {
		$data = array('version' => self::version($root), 'files' => self::checksums($root));
		file_put_contents($root.'/system/checksums.json', json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
	}

	// framework files changed since they were installed, or null when
	// nothing was recorded (a git checkout, or a project from before 2.0)
	static function edits($root) {
		$file = $root.'/system/checksums.json';
		$recorded = is_file($file) ? json_decode(file_get_contents($file), true) : null;
		if (!is_array($recorded) || !isset($recorded['files'])) return null;
		$now = self::checksums($root);
		$edits = array('changed' => array(), 'missing' => array(), 'added' => array());
		foreach ($recorded['files'] as $path => $sum) {
			if (!isset($now[$path])) $edits['missing'][] = $path;
			elseif ($now[$path] !== $sum) $edits['changed'][] = $path;
		}
		foreach ($now as $path => $sum) {
			if (!isset($recorded['files'][$path])) $edits['added'][] = $path;
		}
		return $edits;
	}

	static function has_edits($edits) {
		return $edits && ($edits['changed'] || $edits['missing'] || $edits['added']);
	}

	// ##Getting a release

	// a folder holding a Raster release: a local path (a checkout or an
	// unpacked archive), a .tar.gz file, or a version or branch on GitHub
	static function fetch($source, $work) {
		if (is_dir($source)) {
			// the check an archive gets: --force overrides edited files, not this
			if (!is_file("$source/system/boot.php")) throw new RuntimeException("$source does not hold a Raster release");
			return realpath($source);
		}
		if (preg_match('/\.(tar\.gz|tgz)$/', $source) && is_file($source)) return self::unpack($source, $work);
		$repo = getenv('RASTER_REPO') ?: self::REPO;
		if ($source === 'latest') {
			$release = self::download("https://api.github.com/repos/$repo/releases/latest");
			$info = json_decode($release, true);
			if (!isset($info['tag_name'])) throw new RuntimeException("No published release found for $repo");
			$source = $info['tag_name'];
		}
		$ref = preg_match('/^v?\d+\.\d+/', $source) ? 'refs/tags/v'.ltrim($source, 'v') : 'refs/heads/'.$source;
		$archive = $work.'/release.tar.gz';
		file_put_contents($archive, self::download("https://codeload.github.com/$repo/tar.gz/$ref"));
		return self::unpack($archive, $work);
	}

	// the headers come from the stream: PHP 8.5 deprecates $http_response_header
	static function download($url) {
		$context = stream_context_create(array('http' => array('header' => "User-Agent: raster-update\r\n", 'timeout' => 60, 'ignore_errors' => true)));
		$stream = @fopen($url, 'r', false, $context);
		$body = $stream ? stream_get_contents($stream) : false;
		$meta = $stream ? stream_get_meta_data($stream) : array();
		if ($stream) fclose($stream);
		$status = isset($meta['wrapper_data'][0]) && preg_match('/\s(\d{3})\s/', $meta['wrapper_data'][0], $m) ? (int)$m[1] : 0;
		if ($body === false || $status !== 200) throw new RuntimeException("Could not download $url".($status ? " (HTTP $status)" : ''));
		return $body;
	}

	static function unpack($archive, $work) {
		$target = $work.'/release';
		if (!is_dir($target)) mkdir($target, 0775, true);
		$phar = new PharData($archive);
		$phar->extractTo($target, null, true);
		self::remove_mac_files($target);
		// GitHub archives have one folder at the top
		$entries = array_values(array_diff(scandir($target), array('.', '..')));
		$root = count($entries) === 1 && is_dir("$target/{$entries[0]}") ? "$target/{$entries[0]}" : $target;
		if (!is_file("$root/system/boot.php")) throw new RuntimeException("$archive does not hold a Raster release");
		return $root;
	}

	// macOS tar keeps a file's extended attributes in a ._<name> entry beside
	// it, and a zip made on a Mac carries them in a __MACOSX/ folder. Neither
	// is part of the release: they go before the top folder is looked for,
	// so they are never counted or copied in.
	static function remove_mac_files($dir) {
		$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
		foreach ($iterator as $file) {
			$mac = strpos('/'.substr($file->getPathname(), strlen($dir) + 1).'/', '/__MACOSX/') !== false;
			if ($file->isDir() && !$file->isLink()) {
				if ($mac) rmdir($file->getPathname());
			} elseif ($mac || strpos($file->getFilename(), '._') === 0) {
				unlink($file->getPathname());
			}
		}
	}

	// ##Updating

	// what an update would change: files added, changed and removed
	static function plan($root, $release) {
		$old = self::checksums($root);
		$new = self::checksums($release);
		$plan = array('add' => array(), 'change' => array(), 'remove' => array());
		foreach ($new as $path => $sum) {
			if (!isset($old[$path])) $plan['add'][] = $path;
			elseif ($old[$path] !== $sum) $plan['change'][] = $path;
		}
		foreach ($old as $path => $sum) {
			if (!isset($new[$path])) $plan['remove'][] = $path;
		}
		return $plan;
	}

	// copies the framework files over, after keeping the old ones in
	// <app>/data/backups/; returns the backup folder. A file it can't write
	// or remove stops it, and the old files are put back: the project is
	// never left half updated and recorded as installed.
	static function update($root, $release, $backup_app) {
		$plan = self::plan($root, $release);
		$backup = $root.'/'.$backup_app.'/data/backups/raster-'.self::version($root).'-'.date('Ymd-His');
		foreach (array_merge($plan['change'], $plan['remove']) as $path) {
			self::copy_file($root.'/'.$path, $backup.'/'.$path);
		}
		if (is_file($root.'/system/checksums.json')) self::copy_file($root.'/system/checksums.json', $backup.'/system/checksums.json');
		try {
			foreach ($plan['remove'] as $path) {
				if (!@unlink($root.'/'.$path)) throw new RuntimeException("Could not remove $path");
			}
			foreach (array_merge($plan['add'], $plan['change']) as $path) {
				self::copy_file($release.'/'.$path, $root.'/'.$path, $path);
			}
		} catch (RuntimeException $e) {
			$kept = substr($backup, strlen($root) + 1);
			try { self::restore($root, $backup, $plan); }
			catch (RuntimeException $failed) {
				throw new RuntimeException($e->getMessage().'. Putting the old files back failed too ('.$failed->getMessage()."): they are in $kept/");
			}
			throw new RuntimeException($e->getMessage().'. Nothing was updated: the framework files are as they were (a copy is in '.$kept.'/)');
		}
		self::remove_empty_folders($root);
		if (is_file($root.'/bin/raster')) chmod($root.'/bin/raster', 0755);
		self::record($root);
		return is_dir($backup) ? $backup : null;
	}

	// undoes a stopped update: the backup's files back, the release's new ones gone
	static function restore($root, $backup, $plan) {
		foreach (array_merge($plan['change'], $plan['remove']) as $path) {
			if (is_file($root.'/'.$path) && sha1_file($root.'/'.$path) === sha1_file($backup.'/'.$path)) continue;
			self::copy_file($backup.'/'.$path, $root.'/'.$path, $path);
		}
		foreach ($plan['add'] as $path) {
			if (file_exists($root.'/'.$path) && !@unlink($root.'/'.$path)) throw new RuntimeException("Could not remove $path");
		}
		self::remove_empty_folders($root);
	}

	// folders under system/ the files no longer need
	static function remove_empty_folders($root) {
		foreach (array_reverse(self::folders($root.'/system')) as $dir) {
			if (count(scandir($dir)) === 2) rmdir($dir);
		}
	}

	// $name is what an error calls the file (its path in the project)
	static function copy_file($from, $to, $name = null) {
		if (!is_dir(dirname($to))) @mkdir(dirname($to), 0775, true);
		if (!@copy($from, $to)) throw new RuntimeException('Could not write '.($name === null ? $to : $name));
	}

	static function folders($dir) {
		$folders = array();
		if (!is_dir($dir)) return $folders;
		$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
		foreach ($iterator as $file) if ($file->isDir()) $folders[] = $file->getPathname();
		sort($folders);
		return $folders;
	}

	// ##New projects

	// a new project in $target from the framework at $root, with the
	// starter app (application/ without its data)
	static function create($root, $target) {
		if (file_exists($target) && count(scandir($target)) > 2) throw new RuntimeException("$target is not empty");
		foreach (self::files($root) as $path) self::copy_file($root.'/'.$path, $target.'/'.$path);
		chmod($target.'/bin/raster', 0755);
		$app = $root.'/application';
		$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($app, FilesystemIterator::SKIP_DOTS));
		foreach ($iterator as $file) {
			if (!$file->isFile()) continue;
			$relative = substr($file->getPathname(), strlen($root) + 1);
			// the starter app, not the old documentation theme or local data
			if (preg_match('#^application/(views/test/|data/(?!\.gitignore$)|config/raster-version$)#', $relative)) continue;
			self::copy_file($file->getPathname(), $target.'/'.$relative);
		}
		self::copy_file($root.'/media/.gitignore', $target.'/media/.gitignore');
		file_put_contents($target.'/CLAUDE.md', "@AGENTS.md\n");
		copy($root.'/.mcp.json', $target.'/.mcp.json');
		self::set_app_version($target.'/application', self::version($root));
		self::record($target);
	}

	// ##Upgrades

	// upgrade files newer than $from, up to $to, oldest first
	static function upgrade_files($root, $from, $to) {
		$files = array();
		foreach (glob($root.'/system/upgrades/*.php') ?: array() as $file) {
			$version = basename($file, '.php');
			if (version_compare($version, $from, '>') && version_compare($version, $to, '<=')) $files[$version] = $file;
		}
		uksort($files, 'version_compare');
		return $files;
	}

	// the steps an app still needs; each is array(version, id, description, apply)
	static function pending($root, $app) {
		$app_dir = $root.'/'.$app;
		$context = array('root' => $root, 'app' => $app_dir, 'name' => $app);
		$pending = array();
		$from = self::app_version($app_dir);
		if ($from === null) return $pending;
		foreach (self::upgrade_files($root, $from, self::version($root)) as $version => $file) {
			$steps = include $file;
			foreach ($steps as $id => $step) {
				if (call_user_func($step['needed'], $context)) {
					$pending[] = array('version' => $version, 'id' => $id, 'description' => $step['description'], 'apply' => $step['apply'], 'context' => $context);
				}
			}
		}
		return $pending;
	}

	static function upgrade($root, $app) {
		$done = array();
		foreach (self::pending($root, $app) as $step) {
			$result = call_user_func($step['apply'], $step['context']);
			$done[] = array('version' => $step['version'], 'id' => $step['id'], 'description' => $step['description'], 'result' => is_string($result) ? $result : '');
		}
		if (!self::set_app_version($root.'/'.$app, self::version($root))) {
			$ran = array();
			foreach ($done as $step) $ran[] = $step['version'].' '.$step['id'];
			throw new RuntimeException("Could not write $app/config/raster-version".($ran ? '. These steps ran: '.implode(', ', $ran).'; upgrade checks them again next time' : ''));
		}
		return $done;
	}

	// ##Deprecations

	// uses of things that still work but will go away, found in the app's
	// views, models and config: array(file, line, id, message, allowed).
	//
	// A site can say a use is on purpose, and `doctor` then counts it apart
	// instead of warning about it, for example old dictionaries in one
	// language:
	//
	//   config::set('allow_deprecated')->to(array(
	//       'i18n-lang-variable' => '#^i18n/ro/#',
	//   ));
	//
	// The value is true for the whole app, or one or more patterns over the
	// path inside the app folder.
	static function deprecations($root, $app) {
		$found = array();
		$allowed = class_exists('config') ? (array)config::get('allow_deprecated', array()) : array();
		$rules = include $root.'/system/tools/deprecations.php';
		$app_dir = $root.'/'.$app;
		$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($app_dir, FilesystemIterator::SKIP_DOTS));
		// a rule with `when` counts only while it says the site uses it
		foreach ($rules as $id => $rule) {
			if (isset($rule['when']) && !call_user_func($rule['when'])) unset($rules[$id]);
		}
		$hits = array();
		foreach ($iterator as $file) {
			if (!$file->isFile() || !preg_match('/\.(php|html|rss|atom|xml|json|txt|sql)$/', $file->getFilename())) continue;
			$relative = substr($file->getPathname(), strlen($app_dir) + 1);
			if (strpos($relative, 'data/') === 0) continue;
			$source = file_get_contents($file->getPathname());
			foreach ($rules as $id => $rule) {
				if (isset($rule['in']) && !preg_match($rule['in'], $relative)) continue;
				if (!preg_match_all($rule['pattern'], $source, $matches, PREG_OFFSET_CAPTURE)) continue;
				$hits[$id] = true;
				foreach ($matches[0] as $match) {
					$found[] = array(
						'file' => $app.'/'.$relative,
						'line' => substr_count(substr($source, 0, $match[1]), "\n") + 1,
						'id' => $id,
						'message' => $rule['message'].' (deprecated in '.$rule['since'].', removed in '.$rule['removed_in'].')',
						'allowed' => self::deprecation_allowed($allowed, $id, $relative),
					);
				}
			}
		}
		// a `when` rule its pattern can't place (the setting is made in
		// code) still counts, at the app's config
		foreach ($rules as $id => $rule) {
			if (isset($rule['when']) && empty($hits[$id])) {
				$found[] = array('file' => $app.'/config', 'line' => 0, 'id' => $id, 'message' => $rule['message'].' (deprecated in '.$rule['since'].', removed in '.$rule['removed_in'].')', 'allowed' => self::deprecation_allowed($allowed, $id, 'config'));
			}
		}
		usort($found, function ($a, $b) { return strcmp($a['file'], $b['file']) ?: $a['line'] - $b['line']; });
		return $found;
	}

	// whether config allow_deprecated covers this use
	static protected function deprecation_allowed($allowed, $id, $relative) {
		if (!isset($allowed[$id])) return false;
		if ($allowed[$id] === true) return true;
		foreach ((array)$allowed[$id] as $pattern) {
			if (is_string($pattern) && @preg_match($pattern, $relative)) return true;
		}
		return false;
	}

	// ##What the server in front refuses
	//
	// The rules are in system/private_paths.php. Apache reads them from the
	// .htaccess generated from that file, so check the copy on disk still
	// carries every rule: a site from an older Raster is missing the newer
	// ones. Extra lines of your own are fine.
	static function htaccess_gaps($root) {
		require_once dirname(__DIR__).'/private_paths.php';
		$file = $root.'/.htaccess';
		if (!is_file($file)) return null;
		// the lines in force: a rule that is only in a comment does not count
		$have = array();
		foreach (file($file, FILE_IGNORE_NEW_LINES) as $line) {
			$line = trim($line);
			if ($line !== '' && $line[0] !== '#') $have[$line] = true;
		}
		$missing = array();
		// not a rule but needed all the same: without it MCP over HTTP refuses
		// the right token on PHP-FPM
		if (!isset($have[private_paths::APACHE_AUTHORIZATION])) $missing[] = 'authorization';
		foreach (private_paths::rules() as $rule) {
			foreach ($rule['apache'] as $line) {
				if (!isset($have[trim($line)])) { $missing[] = $rule['id']; break; }
			}
		}
		return $missing;
	}

	// ##Doctor

	// a php.ini size (2M, 512K, 1G) in bytes
	static function bytes($size) {
		$units = array('k' => 1024, 'm' => 1048576, 'g' => 1073741824);
		$unit = strtolower(substr(trim((string)$size), -1));
		return (int)$size * (isset($units[$unit]) ? $units[$unit] : 1);
	}

	// checks a project and one app: array of array(status, title, detail)
	// with status ok, warn or fail
	static function doctor($root, $app, $environment) {
		$checks = array();
		$add = function ($status, $title, $detail = '') use (&$checks) {
			$checks[] = array('status' => $status, 'title' => $title, 'detail' => $detail);
		};
		$app_dir = $root.'/'.$app;

		// PHP
		$add(version_compare(PHP_VERSION, '8.1.0', '>=') ? 'ok' : 'fail', 'PHP '.PHP_VERSION, version_compare(PHP_VERSION, '8.1.0', '>=') ? '' : 'Raster needs PHP 8.1 or newer');
		foreach (array('pdo' => 'fail', 'mbstring' => 'fail', 'json' => 'fail', 'openssl' => 'warn', 'gd' => 'warn', 'phar' => 'warn', 'zlib' => 'warn') as $extension => $severity) {
			if (!extension_loaded($extension)) {
				$why = array('openssl' => 'needed for SMTP over TLS and for `raster update` downloads', 'gd' => 'needed to crop images in the editor', 'phar' => 'needed by `raster update` to unpack releases', 'zlib' => 'needed by `raster update` to unpack releases');
				$add($severity, "PHP extension $extension is missing", isset($why[$extension]) ? $why[$extension] : 'Raster needs it');
			}
		}
		$drivers = class_exists('PDO') ? PDO::getAvailableDrivers() : array();
		if (!in_array('sqlite', $drivers) && !in_array('mysql', $drivers)) $add('fail', 'No PDO driver for SQLite or MySQL');

		// versions
		$framework = self::version($root);
		$app_version = self::app_version($app_dir);
		$pending = self::pending($root, $app);
		if ($pending) {
			$add('fail', "$app is at $app_version, the framework at $framework", count($pending).' upgrade step(s) to run: php bin/raster upgrade');
		} else {
			$add('ok', "Raster $framework");
		}

		// framework files
		$edits = self::edits($root);
		if ($edits === null) {
			$add('warn', 'No record of the framework files as installed', 'An update can\'t tell whether they were edited. `php bin/raster update` records them.');
		} elseif (self::has_edits($edits)) {
			$list = array();
			foreach (array('changed', 'missing', 'added') as $kind) foreach ($edits[$kind] as $path) $list[] = "$kind: $path";
			$add('warn', 'Framework files were edited', implode("\n", $list)."\nAn update would replace them. Move the changes to your app (AGENTS.md, Extending).");
		} else {
			$add('ok', 'Framework files as installed');
		}

		// what must never be served
		$gaps = self::htaccess_gaps($root);
		if ($gaps === null) {
			$add('warn', '.htaccess is missing', "On Apache nothing in the site is private.\nphp bin/raster deploy --config=apache > .htaccess");
		} elseif ($gaps) {
			$add('warn', '.htaccess is missing '.count($gaps).' rule(s): '.implode(', ', $gaps), "It is older than this Raster, or was edited.\nphp bin/raster deploy --config=apache > .htaccess\nBehind nginx or Caddy, `deploy --config=nginx|caddy` prints the same rules.");
		} else {
			$add('ok', '.htaccess has every rule');
		}

		// folders the site writes to
		foreach (array($app.'/data', 'media') as $folder) {
			$path = $root.'/'.$folder;
			if (!is_dir($path)) $add('fail', "$folder/ is missing");
			elseif (!is_writable($path)) $add('fail', "$folder/ is not writable", 'The web server needs to write here');
		}

		// templates and content
		$inspector = new raster_inspector();
		$problems = $inspector->lint();
		$errors = count(array_filter($problems, function ($p) { return $p['severity'] === 'error'; }));
		$add($errors ? 'fail' : (count($problems) ? 'warn' : 'ok'), $errors ? "$errors template error(s)" : (count($problems) ? count($problems).' template warning(s)' : 'Templates'), $problems ? 'php bin/raster lint' : '');
		try {
			$schema = (new raster_schema())->status();
			if ($schema['drift']) {
				$add($environment === 'production' ? 'fail' : 'warn', 'The database and the templates differ', $environment === 'production' ? 'php bin/raster schema --apply' : 'Development creates what is missing on the next request; php bin/raster schema shows it');
			} else {
				$add('ok', 'Database matches the templates');
			}
			// multilingual: a translated field without its column in some
			// language shows the default there and can't be translated (#200 R8)
			if (i18n::enabled()) {
				$lines = array();
				$count = 0;
				foreach ($schema['tables'] as $table) {
					if (empty($table['missing_translations'])) continue;
					$lines[] = $table['table'].': '.implode(', ', $table['missing_translations']);
					$count += count($table['missing_translations']);
				}
				if ($lines) $add($environment === 'production' ? 'fail' : 'warn', "$count language column(s) missing", implode("\n", $lines)."\nphp bin/raster schema --apply adds them, empty: each language shows the default until it is translated");
			}
		} catch (Exception $e) {
			$add('fail', 'No database', $e->getMessage());
		}
		// one IP that sent one form many distinct emails in an hour: many
		// people share it (a proxy Raster can't see through, as Cloudflare
		// is); the web requests note it in today's salt row
		try {
			// in development the posts are the developer's own
			if ($environment === 'production' && cms_store::table_exists('formsalt')) {
				$salt = database::instance('validation')->salt();
				if ($salt && $salt[0]['day'] === date('Y-m-d') && (int)$salt[0]['proxied'] === 1) {
					$add('warn', 'Many people seem to share one address', 'If the site is behind Cloudflare or another proxy, set `trusted_proxies` and `client_ip_header`');
				}
			}
		} catch (Exception $e) {
			// no database is reported above
		}

		// accounts carried over from Raster 1.x keep an unsalted md5 of their
		// password until they next log in: a copy of the database gives those
		// passwords away
		try {
			$old = authentication::old_hashes();
			if ($old) $add('warn', "$old account(s) still have a Raster 1.x password hash (md5)", "It is replaced the next time each of them logs in.\nUntil then a copy of the database gives the password away. Ask them to log in once, or set a new password (it is read from standard input): php bin/raster user <email|name> --password=-");
		} catch (Exception $e) {
			// no database is reported above
		}

		// a token for /mcp too short to be one: mcp::token() takes it as none
		$token = mcp::configured();
		if ($token !== '' && strlen($token) < mcp::TOKEN_MIN) {
			$add($environment === 'production' ? 'fail' : 'warn', 'The MCP token is too short, so MCP over HTTP is off', 'A token under '.mcp::TOKEN_MIN." characters could be guessed, so it counts as none and /mcp answers 404.\nSet RASTER_MCP_TOKEN (or config mcp_token) to ".mcp::TOKEN_MIN.' random characters or more: openssl rand -hex 32');
		}

		// the key form stamps and the newsletter's links are signed with: a
		// file the web server made can be one this user can't read, and a
		// broken one turns stamps off
		$secret = $app_dir.'/data/secret';
		// a site whose views use the newsletter needs the key: without one
		// it takes no sign-up (double opt-in) and no link confirms or unsubscribes
		$newsletter = controller::uses('newsletter');
		$letters = "The newsletter signs its links with the key: without one the sign-up form answers try_again and stores nothing, and no link confirms or unsubscribes";
		if ((string)getenv('RASTER_SECRET') === '' && file_exists($secret) && (!is_readable($secret) || !preg_match('/^[0-9a-f]{64}$/', trim((string)@file_get_contents($secret))))) {
			// doctor runs as whoever typed it, maybe not the web server's
			// user, so it can only say what this user sees
			$add($newsletter && $environment === 'production' ? 'fail' : 'warn', "this user can't read data/secret (or it isn't a key); if the web server can't either, the spam stamp is off".($newsletter ? ' and the newsletter takes no sign-ups' : ''), ($newsletter ? $letters."\n" : '')."Delete it and let the site make it again, or set RASTER_SECRET.\nA new key ends the newsletter links already mailed, and without the key this user can't send an issue (`raster send`)");
		} elseif ($newsletter && (string)getenv('RASTER_SECRET') === '' && !file_exists($secret) && !(is_dir(dirname($secret)) && is_writable(dirname($secret)))) {
			// no file yet and nowhere to make one
			$add($environment === 'production' ? 'fail' : 'warn', 'No key for the newsletter\'s links: there is no data/secret and '.$app.'/data/ can\'t be written to', $letters."\nMake $app/data/ writable for the web server, which makes data/secret at the next request, or set RASTER_SECRET");
		}

		// deprecations, minus the ones config allow_deprecated says are on purpose
		$deprecated = self::deprecations($root, $app);
		$flagged = array_values(array_filter($deprecated, function ($d) { return empty($d['allowed']); }));
		$intended = count($deprecated) - count($flagged);
		if ($flagged) {
			$groups = array();
			foreach ($flagged as $d) {
				$groups[$d['message']][] = $d['line'] ? "{$d['file']}:{$d['line']}" : $d['file'];
			}
			$lines = array();
			foreach ($groups as $message => $places) $lines[] = $message."\n  ".implode("\n  ", $places);
			$add('warn', count($flagged).' use(s) of deprecated features', implode("\n", $lines));
		}
		if ($intended) $add('ok', "$intended use(s) of deprecated features kept on purpose", 'config allow_deprecated');

		// languages (#200 D1): a code Raster can't read is skipped, and
		// multilingual needs two of them; template-only translation is
		// among the deprecations above
		$codes = array_merge((array)config::get('languages', array()), array_values((array)config::get('domain_language', array())));
		$bad = array_values(array_unique(array_filter($codes, function ($l) { return !is_string($l) || !preg_match('/^[a-z]{2,3}(-[a-z0-9]{2,8})?$/i', $l); })));
		if ($bad) {
			$add('fail', 'Language code(s) Raster can\'t read: '.implode(', ', array_map(function ($l) { return var_export($l, true); }, $bad)), "Raster skips them. In languages and domain_language, a code is two or three letters, then an optional region: en, ro, pt-br");
		}
		if (config::get('multilingual') && !i18n::enabled()) {
			$add('fail', 'multilingual is on with fewer than two languages', "The site behaves as if it were off. List two or more, the default first:\nconfig::set('languages')->to(array('en', 'ro'))");
		} elseif (i18n::enabled()) {
			$add('ok', 'Multilingual: '.implode(', ', i18n::available()));
			// on a language's own domain the languages without one are linked
			// on the site's address, which must be a host that takes prefixes
			$domains = array_change_key_case((array)config::get('domain_language', array()));
			$site = parse_url((string)(getenv('RASTER_URL') ?: config::get('site_url')));
			$without = array_filter(i18n::available(), function ($l) use ($domains) { return !in_array(strtolower($l), array_map('strtolower', $domains), true); });
			if ($domains && $without && (empty($site['host']) || isset($domains[strtolower($site['host'])]))) {
				$add('fail', 'domain_language needs the site\'s address', "On a language's own domain Raster can't link to the other languages.\nSet RASTER_URL (or config site_url) to the address that takes the /ro/ prefixes, a host not in domain_language");
			}
		}

		// the time zone today and scheduled items follow
		$zone = config::get('timezone');
		if ($zone && !in_array($zone, timezone_identifiers_list(DateTimeZone::ALL_WITH_BC), true)) {
			$add('fail', "Unknown timezone '$zone'", 'Use a name like Europe/Bucharest (PHP\'s list of time zones)');
		}

		// production settings
		if ($environment === 'production') {
			// get_cfg_var() is what php.ini says; ini_get() has PHP's default (UTC from 8.2)
			if (!$zone && !get_cfg_var('date.timezone')) $add('warn', 'No time zone is set', "today, scheduled items and dates follow the server's clock (".date_default_timezone_get().")\nSet config::set('timezone')->to('Europe/Bucharest') in config/the_app.php");
			$add(config::get('trusted_url') ? 'ok' : 'fail', 'Site address', config::get('trusted_url') ? config::get('link_uri') : 'Set RASTER_URL (or config site_url): emails with links are not sent without it');
			if (config::get('trusted_url') && strpos((string)config::get('link_uri'), 'https://') !== 0) $add('warn', 'The site address is not https');
			$transport = mail::transport();
			if (strpos($transport, 'log://') === 0) $add('warn', 'Mail is written to files, not sent', 'Set RASTER_MAIL to smtp://… or mail://');
			if (!getenv('RASTER_ENV')) $add('warn', 'RASTER_ENV is not set', 'Production is picked from the host name; set RASTER_ENV=production on the server');
			// PHP without a php.ini shows its errors, paths and all
			if (!in_array(strtolower((string)ini_get('display_errors')), array('', '0', 'off', 'false', 'no'), true)) {
				$add('warn', 'display_errors is on in PHP\'s settings', "Raster turns it off for each request, but an error before that (a mistake in config/) still reaches visitors.\nSet display_errors = Off and log_errors = On in php.ini, as php.ini-production does");
			}
			// the editor sends pictures up to cms_editor::UPLOAD_MB, in a request
			// with the rest of its form; stock PHP takes 2M files in 8M requests
			$mb = cms_editor::UPLOAD_MB;
			$upload = ini_get('upload_max_filesize');
			$post = ini_get('post_max_size');
			$where = "in the php.ini of the PHP that serves the site (this command may read another one)";
			if (self::bytes($upload) < $mb * 1048576) $add('warn', "PHP takes uploads up to $upload; the editor sends pictures up to $mb MB", "Larger pictures don't arrive. Set upload_max_filesize = {$mb}M $where");
			if (self::bytes($post) && self::bytes($post) < ($mb + 1) * 1048576) $add('warn', "PHP takes requests up to $post; the editor sends pictures up to $mb MB", "Larger pictures don't arrive. Set post_max_size = ".($mb + 1)."M $where");
		}
		return $checks;
	}
}
