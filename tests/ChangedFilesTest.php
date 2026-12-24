<?php

/**
 * Building a package while the site's files change: Duplicator::buildProcessWireBackup()
 *
 * Duplicator.module is loaded with the few ProcessWire classes and functions it needs here.
 */

namespace ProcessWire {
  if (!class_exists('ProcessWire\WireData', false)) {
    class WireData
    {
    }
    interface Module
    {
    }
    interface ConfigurableModule
    {
    }
    class WireException extends \Exception
    {
    }

    /** Stands for $log and $config */
    class ChangedFilesApi
    {
      public $paths;
      public $lines = array();

      public function save($name, $text)
      {
        $this->lines[] = $text;
      }

      public function message($text)
      {
      }
    }

    function wire($name)
    {
      return $GLOBALS['dupChangedFilesApi'];
    }
  }

  require_once __DIR__ . '/../Duplicator.module';

  /** Changes a file of the site just before the ZIP is written, as an upgrade would */
  class ChangedFilesDuplicator extends Duplicator
  {
    public static $folder;
    public $path;
    public $packageName = 'example';
    public $zip_flush_mbytes = 0;
    public $cronMode = 'none';
    public $ignoredPath = '';
    public $ignoredExtensions = array();
    public $backupWire = 0;
    public $backups = 1;
    public $backupLogs = 0;
    public $backupCache = 0;
    public $backupSessions = 0;
    public $backupVariants = 0;
    public $backupFiles = 0;

    /** @var callable Called with the number of the write, from 1 */
    public $beforeWrite;
    public $writes = 0;

    public function __construct()
    {
    }

    public static function getPath()
    {
      return self::$folder;
    }

    protected function closeZip(\ZipArchive $zip)
    {
      call_user_func($this->beforeWrite, ++$this->writes);
      return @parent::closeZip($zip);
    }

    public function build()
    {
      return $this->buildProcessWireBackup();
    }
  }
}

namespace {

  use ProcessWire\ChangedFilesApi;
  use ProcessWire\ChangedFilesDuplicator;

  /**
   * A small site and a Duplicator to package it
   *
   * @return array [Duplicator, file that the test changes, $log]
   */
  function changedFilesSite($name)
  {
    if (!class_exists('ZipArchive')) skipTest('zip extension not available');
    $root = tempDir() . '/' . $name;
    mkdir("$root/site/assets/backups", 0777, true);
    mkdir("$root/site/modules", 0777, true);
    file_put_contents("$root/index.php", str_repeat('i', 700 * 1024));
    file_put_contents("$root/site/config.php", str_repeat('c', 700 * 1024));
    file_put_contents("$root/site/modules/Example.module", str_repeat('m', 700 * 1024));

    $api = new ChangedFilesApi();
    $api->paths = (object) array('root' => "$root/", 'assets' => "$root/site/assets/");
    $GLOBALS['dupChangedFilesApi'] = $api;

    $duplicator = new ChangedFilesDuplicator();
    $duplicator->path = ChangedFilesDuplicator::$folder = "$root/site/assets/backups";
    return array($duplicator, "$root/site/modules/Example.module", $api);
  }

  function changedFilesZips($duplicator)
  {
    return glob($duplicator->path . '/*.zip');
  }

  function checkChangedFilesPackage($duplicator, $size)
  {
    $zips = changedFilesZips($duplicator);
    checkSame(1, count($zips), 'packages:');
    $zip = new ZipArchive();
    checkSame(true, $zip->open($zips[0]));
    foreach (array('index.php', 'site/config.php', 'site/modules/Example.module') as $file) {
      check($zip->locateName($file) !== false, "$file is not in the package");
    }
    checkSame($size, strlen($zip->getFromName('site/modules/Example.module')), 'changed file:');
    $zip->close();
  }

  test('a site that does not change is archived once', function () {
    list($duplicator, , $log) = changedFilesSite('unchanged');
    $duplicator->beforeWrite = function () {
    };
    check(is_array($duplicator->build()));
    checkSame(1, $duplicator->writes);
    checkSame(array(), $log->lines);
    checkChangedFilesPackage($duplicator, 700 * 1024);
  });

  test('a file that shrinks during the backup: the package is built again', function () {
    list($duplicator, $file, $log) = changedFilesSite('shrinks');
    $duplicator->beforeWrite = function ($write) use ($file) {
      if ($write === 1) file_put_contents($file, 'new version');
      clearstatcache();
    };
    check(is_array($duplicator->build()), 'no package');
    checkSame(2, $duplicator->writes);
    checkSame(1, count($log->lines), 'log lines:');
    check(strpos($log->lines[0], 'building it again') !== false, $log->lines[0]);
    checkChangedFilesPackage($duplicator, strlen('new version'));
  });

  test('an error on every try: no package, and only two tries', function () {
    list($duplicator, $file) = changedFilesSite('always');
    $size = 700 * 1024;
    $duplicator->beforeWrite = function () use ($file, &$size) {
      $size -= 1024;
      file_put_contents($file, str_repeat('m', $size));
      clearstatcache();
    };
    checkSame(false, $duplicator->build());
    checkSame(2, $duplicator->writes);
    checkSame(array(), changedFilesZips($duplicator));
  });

  test('with zip_flush_mbytes, an incomplete package is built again', function () {
    list($duplicator, $file) = changedFilesSite('flush');
    $duplicator->zip_flush_mbytes = 1;
    $duplicator->beforeWrite = function ($write) use ($file) {
      // shrink the file on the first write, or on the second if it was not in the first
      if ($write <= 2) file_put_contents($file, str_repeat('m', 1024 * (700 - $write)));
      clearstatcache();
    };
    check(is_array($duplicator->build()), 'no package');
    checkChangedFilesPackage($duplicator, filesize($file));
  });

  test('with zip_flush_mbytes, a package that stays incomplete is not kept', function () {
    list($duplicator, $file) = changedFilesSite('flush-always');
    $duplicator->zip_flush_mbytes = 1;
    $size = 700 * 1024;
    $duplicator->beforeWrite = function () use ($file, &$size) {
      $size -= 1024;
      file_put_contents($file, str_repeat('m', $size));
      clearstatcache();
    };
    checkSame(false, $duplicator->build());
    checkSame(array(), changedFilesZips($duplicator));
  });
}
