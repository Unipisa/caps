<?php
declare(strict_types=1);

namespace App\Test\TestCase\Service\Analytics;

use App\GraphQL\AnalyticsSchema;
use App\GraphQL\AnalyticsExecutor;
use App\Service\Analytics\RecordQueries;
use Cake\Database\Connection;
use Cake\Database\Driver\Sqlite;
use PHPUnit\Framework\TestCase;

final class RecordQueriesTest extends TestCase
{
    private Connection $connection;
    private RecordQueries $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->connection = new Connection(['driver' => Sqlite::class, 'database' => ':memory:']);
        foreach ([
            'CREATE TABLE users (id INTEGER, username TEXT, name TEXT, givenname TEXT, surname TEXT, number TEXT, email TEXT, admin BOOLEAN, supervisor BOOLEAN, password TEXT)',
            'CREATE TABLE degrees (id INTEGER, name TEXT, academic_year INTEGER)',
            'CREATE TABLE curricula (id INTEGER, name TEXT, degree_id INTEGER)',
            'CREATE TABLE proposals (id INTEGER, user_id INTEGER, curriculum_id INTEGER, state TEXT, modified TEXT, submitted_date TEXT, approved_date TEXT, note TEXT)',
            'CREATE TABLE exams (id INTEGER, name TEXT, code TEXT, sector TEXT, credits INTEGER)',
            'CREATE TABLE proposal_auths (id INTEGER, proposal_id INTEGER, email TEXT, created TEXT, secret TEXT)',
            'CREATE TABLE tags (id INTEGER, name TEXT)',
            'CREATE TABLE tags_exams (tag_id INTEGER, exam_id INTEGER)',
            'CREATE TABLE chosen_exams (id INTEGER, proposal_id INTEGER, exam_id INTEGER, credits INTEGER, chosen_year INTEGER, compulsory_group_id INTEGER, compulsory_exam_id INTEGER, free_choice_exam_id INTEGER)',
            'CREATE TABLE chosen_free_choice_exams (id INTEGER, proposal_id INTEGER, name TEXT, credits INTEGER, chosen_year INTEGER)',
            'CREATE TABLE attachments (id INTEGER, proposal_id INTEGER, user_id INTEGER, filename TEXT, mimetype TEXT, created TEXT, comment TEXT, data BLOB)',
            'CREATE TABLE form_templates (id INTEGER, name TEXT)',
            'CREATE TABLE forms (id INTEGER, user_id INTEGER, form_template_id INTEGER, state TEXT, modified TEXT, date_submitted TEXT, date_managed TEXT, data TEXT, template_text TEXT)',
            'CREATE TABLE form_attachments (id INTEGER, form_id INTEGER, user_id INTEGER, filename TEXT, mimetype TEXT, created TEXT, comment TEXT, data BLOB)',
            "INSERT INTO users VALUES (1,'student1','Alice Test','Alice','Test','123','alice@example.org',0,0,'secret-hash'),(2,'student2','Bob Test','Bob','Test','456','bob@example.org',0,0,'secret-hash')",
            "INSERT INTO degrees VALUES (1,'Mathematics',2025)",
            "INSERT INTO curricula VALUES (1,'Pure',1)",
            "INSERT INTO proposals VALUES (1,1,1,'approved','2025-01-01',NULL,NULL,'Note'), (2,1,1,'draft','2025-01-02',NULL,NULL,NULL), (3,2,1,'approved','2025-01-03',NULL,NULL,NULL)",
            "INSERT INTO proposal_auths VALUES (1,1,'review@example.org','2025-01-03','secret-value')",
            "INSERT INTO tags VALUES (1,'tag-one')",
            "INSERT INTO tags_exams VALUES (1,1)",
            "INSERT INTO exams VALUES (1,'Analysis','MAT1','MAT/05',9)",
            "INSERT INTO chosen_exams VALUES (1,1,1,9,2,NULL,NULL,NULL), (2,3,1,6,1,NULL,NULL,NULL)",
            "INSERT INTO chosen_free_choice_exams VALUES (1,1,'External course',3,2)",
            "INSERT INTO attachments VALUES (1,1,2,'plan.pdf','application/pdf',NULL,'Comment','private bytes'),(2,3,2,'other.pdf','application/pdf',NULL,NULL,'private bytes')",
            "INSERT INTO form_templates VALUES (1,'Request')",
            "INSERT INTO forms VALUES (1,1,1,'submitted',NULL,NULL,NULL,'{\"answer\":42}','Template'), (2,2,1,'draft',NULL,NULL,NULL,'{}','Template')",
            "INSERT INTO form_attachments VALUES (1,1,2,'support.pdf','application/pdf',NULL,NULL,'private bytes'), (2,2,2,'other.pdf','application/pdf',NULL,NULL,'private bytes')",
        ] as $sql) {
            $this->connection->execute($sql);
        }
        $this->service = new RecordQueries($this->connection);
    }

    protected function tearDown(): void
    {
        $this->connection->getDriver()->disconnect();
        parent::tearDown();
    }

    private function query(string $query): array
    {
        return AnalyticsSchema::execute($query, null, null, static fn () => [], [], $this->service->fetch(...));
    }

    public function testProposalWithExamsAndAttachments(): void
    {
        $result = $this->query('{ proposal(id:1) { id userId degreeName academicYear state note
            chosenExams { rows { id name credits chosenYear compulsoryGroupId } }
            chosenFreeChoiceExams { rows { name credits } }
            attachments { rows { id filename userId proposalId downloadPath } truncated } } }');
        self::assertArrayNotHasKey('errors', $result, json_encode($result));
        $proposal = $result['data']['proposal'];
        self::assertSame('APPROVED', $proposal['state']);
        self::assertSame('Mathematics', $proposal['degreeName']);
        self::assertSame(9, $proposal['chosenExams']['rows'][0]['credits']);
        self::assertNull($proposal['chosenExams']['rows'][0]['compulsoryGroupId']);
        self::assertSame('External course', $proposal['chosenFreeChoiceExams']['rows'][0]['name']);
        self::assertSame([['id' => 1, 'filename' => 'plan.pdf', 'userId' => 2, 'proposalId' => 1, 'downloadPath' => '/attachments/view/1']], $proposal['attachments']['rows']);
    }

    public function testUserOwnRecordsOnlyAndPagination(): void
    {
        $result = $this->query('{ user(id:1) { id username admin proposals(limit:1) { rows { id } truncated }
            forms { rows { id templateName dataJson attachments {rows {id filename}} } truncated } } }');
        self::assertArrayNotHasKey('errors', $result, json_encode($result));
        $user = $result['data']['user'];
        self::assertFalse($user['admin']);
        self::assertSame(['rows' => [['id' => 1]], 'truncated' => true], $user['proposals']);
        self::assertSame([1], array_column($user['forms']['rows'], 'id'));
        self::assertSame('{"answer":42}', $user['forms']['rows'][0]['dataJson']);
        self::assertSame([['id' => 1, 'filename' => 'support.pdf']], $user['forms']['rows'][0]['attachments']['rows']);
        self::assertSame([2], array_column($this->service->fetch('proposals', ['userId' => 1, 'afterId' => 1])['rows'], 'id'));
    }

    public function testFiltersSearchMissingAndSensitiveFields(): void
    {
        self::assertSame([1], array_column($this->service->fetch('proposals', ['userId' => 1, 'state' => 'approved'])['rows'], 'id'));
        self::assertSame([1], array_column($this->service->fetch('users', ['search' => 'ALICE'])['rows'], 'id'));
        self::assertSame([], $this->service->fetch('users', ['search' => '%'])['rows']);
        self::assertNull($this->query('{ user(id:99) { id } }')['data']['user']);
        self::assertArrayNotHasKey('password', $this->service->fetch('user', ['id' => 1]));
        self::assertArrayNotHasKey('data', $this->service->fetch('formAttachments', ['formId' => 1])['rows'][0]);
        self::assertArrayHasKey('errors', $this->query('{ user(id:1) { password } }'));
        self::assertArrayHasKey('errors', $this->query('{ proposal(id:1) { attachments { rows { data } } } }'));
        self::assertArrayHasKey('errors', AnalyticsSchema::execute('{ users { rows { id } } }', null, null, fn () => []));
        self::assertArrayHasKey('errors', $this->query('{ proposals(limit:101) { rows { id } } }'));
        self::assertArrayHasKey('errors', $this->query('{ user(id:1) { id } proposals { truncated } }'));
    }

    public function testFormContentLimit(): void
    {
        $this->connection->update('forms', ['data' => json_encode(str_repeat('x', 33000))], ['id' => 1]);
        $result = $this->query('{ form(id:1) { id dataJson } }');
        self::assertSame(1, $result['data']['form']['id']);
        self::assertNull($result['data']['form']['dataJson']);
        self::assertArrayHasKey('errors', $result);
    }

    public function testNestedBudget(): void
    {
        $fields = [];
        for ($i = 0; $i < 25; $i++) {
            $fields[] = 'a' . $i . ': forms { truncated }';
        }
        $result = $this->query('{ user(id:1) { ' . implode(' ', $fields) . ' } }');
        self::assertArrayHasKey('errors', $result);
        self::assertStringContainsString('24-selection budget', $result['errors'][0]['message']);
    }
    public function testOptInControlsProductionSchemaWithoutConnectingToDatabase(): void
    {
        $previous = getenv('CAPS_ANALYTICS_RECORDS_ENABLED');
        try {
            putenv('CAPS_ANALYTICS_RECORDS_ENABLED=false');
            $query = '{ __type(name:"Query") { fields { name } } }';
            $disabled = AnalyticsExecutor::execute($query);
            self::assertNotContains('users', array_column($disabled['data']['__type']['fields'], 'name'));
            putenv('CAPS_ANALYTICS_RECORDS_ENABLED=true');
            $enabled = AnalyticsExecutor::execute($query);
            self::assertContains('users', array_column($enabled['data']['__type']['fields'], 'name'));
            self::assertContains('proposal', array_column($enabled['data']['__type']['fields'], 'name'));
        } finally {
            putenv($previous === false ? 'CAPS_ANALYTICS_RECORDS_ENABLED' : 'CAPS_ANALYTICS_RECORDS_ENABLED=' . $previous);
        }
    }

    public function testBatchedProposalRelationshipsAndFilters(): void
    {
        $result = $this->query('{ proposals(ids:[1,3], studentSearch:"Test") { rows {
            id user { id name } curriculum { id degree { name } }
            chosenExams { rows { id exam { code tags { rows { name } } } } }
            opinionRequests { rows { email created } }
            attachments { rows { author { id } } }
        } nextCursor } }');
        self::assertArrayNotHasKey('errors', $result, json_encode($result));
        $rows = $result['data']['proposals']['rows'];
        self::assertSame([1,3], array_column($rows, 'id'));
        self::assertSame('Alice Test', $rows[0]['user']['name']);
        self::assertSame('Bob Test', $rows[1]['user']['name']);
        self::assertSame('tag-one', $rows[0]['chosenExams']['rows'][0]['exam']['tags']['rows'][0]['name']);
        self::assertSame('review@example.org', $rows[0]['opinionRequests']['rows'][0]['email']);
        self::assertSame([], $rows[1]['opinionRequests']['rows']);
        self::assertArrayHasKey('errors', $this->query('{ proposal(id:1) { auths { rows { secret } } } }'));
        self::assertSame([1,3], array_column($this->service->fetch('proposals', ['examSearch' => 'Analysis'])['rows'], 'id'));
        self::assertSame([1], array_column($this->service->fetch('proposals', ['freeExamSearch' => 'External'])['rows'], 'id'));
    }

}
