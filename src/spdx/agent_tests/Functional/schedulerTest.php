<?php
/*
 SPDX-FileCopyrightText: © 2015 Siemens AG
 SPDX-FileCopyrightText: © 2017 TNG Technology Consulting GmbH

 SPDX-License-Identifier: GPL-2.0-only
*/
/**
 * @dir
 * @brief Functional test cases for spdx agent
 * @file
 * @brief Functional test cases for spdx agent and scheduler interaction
 */
/**
 * @namespace Fossology::Spdx::Test
 * @brief Namespace to hold test cases for spdx agent
 */
namespace Fossology\Spdx\Test;

use Fossology\Lib\Db\DbManager;
use Fossology\Lib\Test\TestInstaller;
use Fossology\Lib\Test\TestPgDb;
use ZipArchive;

include_once(__DIR__.'/../../../lib/php/Test/Agent/AgentTestMockHelper.php');
include_once(__DIR__.'/SchedulerTestRunnerCli.php');

/**
 * @class SchedulerTest
 * @brief Tests for Spdx agent and scheduler interaction
 */
class SchedulerTest extends \PHPUnit\Framework\TestCase
{
  private const CUSTOM_LICENSE_TEXT = "Custom License C\nSecond line with \"quotes\".";
  private const NONE_LICENSE = 'https://spdx.org/rdf/3.0.0/terms/ExpandedLicensing/NoneLicense';
  private const NO_ASSERTION_LICENSE = 'https://spdx.org/rdf/3.0.0/terms/ExpandedLicensing/NoAssertionLicense';

  public $agentDir;
  public $assertCountBefore;

  /** @var int $userId
   * User id to be used
   */
  private $userId = 2;
  /** @var int $groupId
   * Group id to be used
   */
  private $groupId = 2;

  /** @var TestPgDb $testDb
   * Test db
   */
  private $testDb;
  /** @var DbManager $dbManager
   * DBManager to use
   */
  private $dbManager;
  /** @var TestInstaller $testInstaller
   * TestInstaller object
   */
  private $testInstaller;
  /** @var SchedulerTestRunnerCli $runnerCli
   * SchedulerTestRunnerCli object
   */
  private $runnerCli;

  /**
   * @brief Setup test db
   */
  protected function setUp() : void
  {
    $this->testDb = new TestPgDb("spdxtest");
    $this->dbManager = $this->testDb->getDbManager();

    $this->runnerCli = new SchedulerTestRunnerCli($this->testDb);
    $this->assertCountBefore = \Hamcrest\MatcherAssert::getCount();

    $this->agentDir = dirname(__DIR__, 4) . '/build/src/spdx';
  }

  /**
   * @brief Teardown test db
   */
  protected function tearDown() : void
  {
    $this->testDb->fullDestruct();
    $this->testDb = null;
    $this->dbManager = null;
  }

  /**
   * @brief Setup test repo
   */
  private function setUpRepo()
  {
    $sysConf = $this->testDb->getFossSysConf();
    $this->testInstaller = new TestInstaller($sysConf);
    $this->testInstaller->init();
    $this->testInstaller->cpRepo();
    $this->testInstaller->install($this->agentDir);
  }

  /**
   * @brief Teardown test repo
   */
  private function rmRepo()
  {
    $this->testInstaller->uninstall($this->agentDir);
    $this->testInstaller->rmRepo();
    $this->testInstaller->clear();
  }

  /**
   * @brief Setup tables required for test
   */
  private function setUpTables()
  {
    $this->testDb->createPlainTables(array(),true);
    $this->testDb->createInheritedTables();
    $this->dbManager->queryOnce("CREATE TABLE copyright_ars () INHERITS (ars_master)");

    $this->testDb->createSequences(array('agent_agent_pk_seq','pfile_pfile_pk_seq','upload_upload_pk_seq',
      'nomos_ars_ars_pk_seq','license_file_fl_pk_seq','license_ref_rf_pk_seq',
      'license_ref_bulk_lrb_pk_seq','clearing_decision_clearing_decision_pk_seq',
      'clearing_event_clearing_event_pk_seq'));
    $this->testDb->createConstraints(array('agent_pkey','pfile_pkey','upload_pkey_idx',
      'FileLicense_pkey','clearing_event_pkey'));
    $this->testDb->alterTables(array('agent','pfile','upload','ars_master','license_ref_bulk','license_set_bulk',
      'clearing_event','clearing_decision','license_file','license_ref','highlight'));

    $this->testDb->insertData(array('mimetype_ars','pkgagent_ars','ununpack_ars','decider_ars'),true,__DIR__.'/fo_report.sql');
    $this->testDb->resetSequenceAsMaxOf('agent_agent_pk_seq', 'agent', 'agent_pk');
  }

  /**
   * @brief Get the heart count from agent
   */
  private function getHeartCount($output)
  {
    $matches = array();
    if (preg_match("/.*HEART: ([0-9]*).*/", $output, $matches)) {
      return intval($matches[1]);
    }
    return -1;
  }

  /**
   * @brief Test spdx agent for RDF
   *
   * Calls runAndTestReportRDF()
   */
  public function testSpdxForNormalUploadtreeTable()
  {
    $this->setUpTables();
    $this->setUpRepo();
    $this->runAndTestReportRDF();
  }

  /**
   * @brief Test spdx agent for RDF
   *
   * Calls runAndTestReportRDF() with a special uploadtree table
   */
  public function testSpdxForSpecialUploadtreeTable()
  {
    $this->setUpTables();
    $this->setUpRepo();

    $uploadId = 1;
    $this->dbManager->queryOnce("ALTER TABLE uploadtree_a RENAME TO uploadtree_$uploadId", __METHOD__.'.alterUploadtree');
    $this->dbManager->getSingleRow("UPDATE upload SET uploadtree_tablename=$1 WHERE upload_pk=$2",
            array("uploadtree_$uploadId",$uploadId),__METHOD__.'.alterUpload');

    $this->runAndTestReportRDF($uploadId);
  }

  public static function spdxThreeJsonFormats(): array
  {
    return [
      'JSON' => ['spdx3json'],
      'JSON-LD' => ['spdx3jsonld'],
    ];
  }

  /**
   * @dataProvider spdxThreeJsonFormats
   */
  public function testSpdxThreeFileLicenseRelationships(string $format): void
  {
    $this->setUpTables();
    // Keep the License C clearing on test1.dtd and leave test2.dtd with
    // scanner evidence only. Condor-1.1 keeps its decision without any license.
    $this->dbManager->queryOnce(
      "UPDATE license_ref SET rf_shortname = 'MIT', rf_spdx_id = 'MIT',
        rf_fullname = 'MIT License' WHERE rf_pk = 272"
    );
    $this->dbManager->queryOnce("DELETE FROM license_file WHERE fl_pk NOT IN (8, 9)");
    $this->dbManager->queryOnce("UPDATE license_file SET rf_fk = 272 WHERE fl_pk IN (8, 9)");
    $this->dbManager->queryOnce(
      "DELETE FROM clearing_decision_event WHERE clearing_decision_fk <> 10"
    );
    $this->dbManager->queryOnce("DELETE FROM clearing_decision WHERE clearing_decision_pk NOT IN (10, 14)");
    $this->dbManager->getSingleRow(
      'UPDATE clearing_event SET reportinfo = $1 WHERE clearing_event_pk = 5 RETURNING clearing_event_pk',
      [self::CUSTOM_LICENSE_TEXT],
      __METHOD__ . '.customLicenseText'
    );
    $this->setUpRepo();

    try {
      [$success, $output, $exitCode] = $this->runnerCli->run(
        1, $this->userId, $this->groupId, 7, "--outputFormat=$format"
      );
      $this->assertTrue($success);
      $this->assertSame(0, $exitCode, $output);
      $row = $this->dbManager->getSingleRow(
        'SELECT filepath FROM reportgen WHERE job_fk = $1 AND upload_fk = $2',
        [7, 1],
        __METHOD__
      );
      $this->assertNotEmpty($row, $output);
      $this->assertFileExists($row['filepath']);
      $report = json_decode(file_get_contents($row['filepath']), true, 512, JSON_THROW_ON_ERROR);
      $this->assertSpdxThreeFileLicenseRelationships(
        $format === 'spdx3jsonld' ? $report['@graph'] : $report
      );
    } finally {
      if (isset($row['filepath']) && is_file($row['filepath'])) {
        unlink($row['filepath']);
      }
      $this->rmRepo();
    }
  }

  private function assertSpdxThreeFileLicenseRelationships(array $elements): void
  {
    $licenses = [
      'http://spdx.org/licenses/MIT' => 'MIT',
      'https://spdx.org/licenses/MIT' => 'MIT',
      self::NONE_LICENSE => self::NONE_LICENSE,
      self::NO_ASSERTION_LICENSE => self::NO_ASSERTION_LICENSE,
    ];
    $files = [];
    foreach ($elements as $element) {
      switch ($element['type']) {
        case 'software_File':
          $files[basename($element['name'])] = $element['spdxId'];
          break;
        case 'expandedlicensing_ListedLicense':
          if (($element['name'] ?? null) === 'MIT License') {
            $licenses[$element['spdxId']] = 'MIT';
          }
          break;
        case 'expandedlicensing_CustomLicense':
          if (($element['name'] ?? null) === 'License C') {
            $this->assertSame(self::CUSTOM_LICENSE_TEXT, $element['simplelicensing_licenseText']);
            $licenses[$element['spdxId']] = 'License C';
          }
          break;
        case 'expandedlicensing_IndividualLicensingInfo':
          if (str_ends_with($element['spdxId'], '#NoAssertionLicense')) {
            $licenses[$element['spdxId']] = 'NoAssertion';
          }
          break;
      }
    }

    $this->assertArrayHasKey('test1.dtd', $files);
    $this->assertArrayHasKey('test2.dtd', $files);
    $this->assertArrayHasKey('condor-1.1', $files);
    $relationships = [];
    $relationshipIds = [];
    foreach ($elements as $element) {
      if ($element['type'] !== 'Relationship') {
        continue;
      }
      $this->assertNotEmpty($element['spdxId']);
      $relationshipIds[] = $element['spdxId'];
      $type = $element['relationshipType'];
      if (!in_array($type, ['hasDeclaredLicense', 'hasConcludedLicense'], true)) {
        continue;
      }
      $this->assertNotEmpty($element['to']);
      foreach ($element['to'] as $target) {
        $this->assertArrayHasKey($target, $licenses, "$type must target license information");
        $relationships[$element['from']][$type][] = $licenses[$target];
      }
    }

    $this->assertSame(['MIT'], $relationships[$files['test1.dtd']]['hasDeclaredLicense'] ?? []);
    $this->assertSame(['License C'], $relationships[$files['test1.dtd']]['hasConcludedLicense'] ?? []);
    $this->assertSame(['MIT'], $relationships[$files['test2.dtd']]['hasDeclaredLicense'] ?? []);
    $secondConclusion = $relationships[$files['test2.dtd']]['hasConcludedLicense'] ?? [];
    $this->assertSame([self::NO_ASSERTION_LICENSE], $secondConclusion);
    $this->assertSame([self::NONE_LICENSE], $relationships[$files['condor-1.1']]['hasConcludedLicense'] ?? []);
    $this->assertSame([], $relationships[$files['condor-1.1']]['hasDeclaredLicense'] ?? []);
    $this->assertCount(count($relationshipIds), array_unique($relationshipIds), 'Relationship IDs must be unique');
  }

  /**
   * @brief Run jobs from queue
   * @param int $uploadId
   * @param int $jobId
   */
  public function runJobFromJobque($uploadId, $jobId)
  {
    list($success,$output,$retCode) = $this->runnerCli->run($uploadId, $this->userId, $this->groupId, $jobId);

    assertThat('cannot run runner', $success, equalTo(true));
    assertThat('report failed: "'.$output.'"', $retCode, equalTo(0));
    assertThat($this->getHeartCount($output), greaterThan(0));
  }

  /**
   * @brief Get the file path for report from DB
   * @param int $uploadId
   * @param int $jobId
   * @return string
   */
  public function getReportFilepathFromJob($uploadId, $jobId)
  {
    $row = $this->dbManager->getSingleRow("SELECT upload_fk,job_fk,filepath FROM reportgen WHERE job_fk = $1", array($jobId),
      "reportFileName");
    assertThat($row, hasKeyValuePair('upload_fk', $uploadId));
    assertThat($row, hasKeyValuePair('job_fk', $jobId));
    $filepath = $row['filepath'];
    assertThat($filepath, endsWith('.rdf'));
    $this->assertFileExists($filepath, "RDF report does not exists.");

    return $filepath;
  }

  /**
   * @brief Create RDF report and check it
   * @param int $uploadId Default 1
   * \test
   * -# Run job from queue runJobFromJobque()
   * -# Get the report path
   * -# Check if report contains a known string
   * -# Check if report does not contain emails
   * -# Verify RDF format
   */
  public function runAndTestReportRDF($uploadId=1)
  {
    $jobId=7;

    $this->runJobFromJobque($uploadId, $jobId);
    $filepath = $this->getReportFilepathFromJob($uploadId, $jobId);

    $copyrightStatement = 'Copyright (C) 1991-2, RSA Data Security, Inc. Created 1991. All rights reserved';
    assertThat(file_get_contents($filepath), stringContainsInOrder($copyrightStatement));

    $email = 'condor-admin@cs.wisc.edu';
    assertThat(file_get_contents($filepath), not(stringContainsInOrder($email)));

    $this->addToAssertionCount(\Hamcrest\MatcherAssert::getCount()-$this->assertCountBefore);

    $this->verifyRdf($filepath);
    $this->rmRepo();
  }

  /**
   * @brief Use SPDX toolkit to verify RDF file format
   * @param string $filepath File to verify
   */
  protected function verifyRdf($filepath)
  {
    $toolJarFile = $this->pullSpdxTools();

    $verification = exec("java -jar $toolJarFile Verify $filepath");
    assertThat($verification,equalTo('This SPDX Document is valid.'));
    unlink($filepath);
  }

  /**
   * @brief Pull SPDX toolkit from github if not found
   *
   * -# Verify if Java is installed
   * -# Pull version 1.1.4
   * -# Store only tools-java-1.1.4-jar-with-dependencies.jar
   * @return string Jar file path
   */
  protected function pullSpdxTools()
  {
    $this-> verifyJavaIsInstalled();

    $version='1.1.4';
    $tag='v'.$version;

    $jarFileBasename = 'tools-java-'.$version.'-jar-with-dependencies.jar';
    $jarFile = __DIR__.'/'.$jarFileBasename;
    if (!file_exists($jarFile)) {
      $zipFile = __DIR__ . "/spdx-tools-java-$version.zip";
      file_put_contents($zipFile, fopen("https://github.com/spdx/tools-java/releases/download/$tag/tools-java-$version.zip", 'r'));
      $zip = new ZipArchive;
      if ($zip->open($zipFile) === TRUE) {
        $zip->extractTo(__DIR__, [$jarFileBasename]);
        $zip->close();
      }
      unlink($zipFile);
    }
    $this->assertFileExists($jarFile, 'could not download SPDXTools');
    return $jarFile;
  }

  /**
   * @brief Verify if java is intalled on the system
   */
  protected function verifyJavaIsInstalled()
  {
    $lines = '';
    $returnVar = 0;
    exec('which java', $lines, $returnVar);
    $this->assertEquals(0,$returnVar,'java required for this test');
  }
}
