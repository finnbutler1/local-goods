<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Mail\InviteEmail;
use App\Models\Employee;
use App\Models\EmployeeGroup;
use App\Models\Employer;
use App\Models\Invitation;
use App\Models\OrganizationMembership;
use App\Models\User;
use App\Services\EmployeeGroups;
use App\Services\EmployeeLeaving;
use App\Services\Invitations\Invitations;
use App\Services\Roster\ListFile;
use App\Services\Roster\ListInvites;
use App\Services\Roster\ListUpload;
use App\Services\Roster\NameMatch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\PlacesMerchantsInTheDistrict;
use Tests\Concerns\SendsEmail;
use Tests\Concerns\SubmitsRealForms;
use Tests\TestCase;

/** Adding many people from a CSV file (ADR 0061): bad files, duplicates, what is kept, and the invites. */
class ListUploadTest extends TestCase
{
    use PlacesMerchantsInTheDistrict, RefreshDatabase, SendsEmail, SubmitsRealForms;

    private Employer $employer;

    private User $hr;

    protected function setUp(): void
    {
        parent::setUp();
        $this->emailOn();
        $this->employer = Employer::create(['name' => 'Example Employer', 'monthly_allowance_cents' => 15000, 'staff_count' => 10, 'district_id' => $this->inTheDistrict()['district_id']]);
        $this->hr = User::factory()->role(Role::EmployerAdmin)->withoutMembership()->create();
        OrganizationMembership::ensure($this->hr, Role::EmployerAdmin, $this->employer);
        $this->actingAs($this->hr);
    }

    private function upload(string $contents, string $as = 'list.csv'): TestResponse
    {
        return $this->from(route('employer.upload'))->post(route('employer.upload.check'), ['file' => UploadedFile::fake()->createWithContent($as, $contents)]);
    }

    /** @return array<int, array{string, ?string}> row number => status and why */
    private function rows(string $contents): array
    {
        return collect($this->upload($contents)->assertOk()->viewData('checked'))->mapWithKeys(fn ($r) => [$r['row'] => [$r['status'], $r['why']]])->all();
    }

    /** @param  list<int>  $rows */
    private function add(string $contents, array $rows): TestResponse
    {
        $form = self::formIn($this->upload($contents)->assertOk()->getContent(), route('employer.upload.store'));

        return $this->post(route('employer.upload.store'), ['rows' => array_map(strval(...), $rows)] + $form);
    }

    private function names(): array
    {
        return Employee::where('employer_id', $this->employer->id)->orderBy('id')->pluck('display_name')->all();
    }

    // ---- Formulas

    public function test_a_file_with_formulas_shows_each_one_and_never_adds_it(): void
    {
        $file = "name,work email,group\n"
            ."=HYPERLINK(\"http://x.invalid\"),a@inbox.test,\n".'"=cmd|\' /C calc\'!A1",b@inbox.test,'."\n+1 Ann,c@inbox.test,\n-Ben Fine,d@inbox.test,\n@SUM(A1),e@inbox.test,\n"
            ."\"  =1+1\",f@inbox.test,\n\"\t=1+1\",g@inbox.test,\n＝1+1,h@inbox.test,\nGood Person,=1+1,\nOther Person,i@inbox.test,=1+1\nFine Name,fine@inbox.test,\n";
        $rows = $this->rows($file);

        foreach (range(2, 11) as $n) {
            $this->assertSame(ListUpload::ERROR, $rows[$n][0], "Row {$n}");
            $this->assertStringContainsString('starts like a spreadsheet formula', $rows[$n][1], "Row {$n}");
        }
        $this->assertSame([ListUpload::READY, null], $rows[12]);
        $this->assertSame([], $this->names(), 'Checking saves nothing');

        // Ticked anyway, by editing the page: refused, and the good row isn't added either.
        $this->add($file, [2, 12])->assertSessionHas('error', ListUpload::CHANGED);
        $this->assertSame([], $this->names());
        $this->add($file, [12])->assertSessionHas('status', 'Added 1 person to the roster. Nobody was invited or given credits yet. Send their invites below.');
        $this->assertSame(['Fine Name'], $this->names());
    }

    // ---- Big files

    public function test_ten_thousand_rows_are_refused_quickly_and_whole(): void
    {
        $short = "name\n".implode("\n", array_map(fn ($n) => "Ann Lee {$n}", range(1, 10000)));
        $long = "name,work email\n".implode("\n", array_map(fn ($n) => "Test Person {$n},person{$n}@inbox.test", range(1, 10000)));
        $this->assertLessThan(ListFile::MOST_BYTES, strlen($short));
        $this->assertGreaterThan(ListFile::MOST_BYTES, strlen($long));

        $from = microtime(true);
        $this->upload($short)->assertRedirect(route('employer.upload'))->assertSessionHasErrors(['file' => ListFile::TOO_MANY_ROWS]);
        $this->upload($long)->assertSessionHasErrors(['file' => ListFile::TOO_BIG]);
        $this->assertLessThan(3, microtime(true) - $from);
        $this->assertSame([], $this->names());

        // 200 is fine, 201 isn't. Two hundred people already here don't slow it down.
        $people = fn (int $n) => "name\n".implode("\n", array_map(fn ($i) => 'Person '.str_repeat(chr(65 + intdiv($i, 26)), 4).str_repeat(chr(65 + $i % 26), 4), range(0, $n - 1)));
        $this->assertCount(200, $this->rows($people(200)));
        $this->upload($people(201))->assertSessionHasErrors(['file' => ListFile::TOO_MANY_ROWS]);
        $this->add($people(200), range(2, 201))->assertSessionHas('status');
        $this->assertCount(200, $this->names());
    }

    // ---- The wrong format

    #[DataProvider('wrongFiles')]
    public function test_a_file_we_cannot_read_for_certain_is_refused_with_what_to_do(string $contents, string $why): void
    {
        $this->upload($contents, 'list.csv')->assertRedirect(route('employer.upload'))->assertSessionHasErrors(['file' => $why]);
        $this->assertSame([], $this->names());
    }

    public static function wrongFiles(): array
    {
        return [
            'Excel (.xlsx) renamed' => ["PK\x03\x04\x14\x00\x06\x00rest", ListFile::EXCEL],
            'old Excel (.xls)' => ["\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1rest", ListFile::EXCEL],
            'Excel Unicode text' => ["\xFF\xFEn\x00a\x00m\x00e\x00", ListFile::NOT_UTF8],
            'PDF' => ["%PDF-1.7\nname\nAnn", ListFile::NOT_TEXT],
            'a picture' => ["\x89PNG\r\n\x1a\n\x00\x00", ListFile::NOT_TEXT],
            'Windows letters' => ["name\nJos\xE9 N\xFA\xF1ez\n", ListFile::NOT_UTF8],
            'letters already broken' => ["name\nJosÃ© NÃºÃ±ez\n", ListFile::NOT_UTF8],
            'letters already lost' => ["name\nJos\u{FFFD}\n", ListFile::NOT_UTF8],
            'empty' => ["\xEF\xBB\xBF", ListFile::EMPTY],
            'only spaces' => [" \n \n", ListFile::EMPTY],
            'no column names' => ["Ann Lee,ann@inbox.test\n", ListFile::NO_HEADER],
            'a web page' => ['<html><body>name</body></html>', ListFile::NO_HEADER],
            'no people' => ["name,work email\n,,\n", ListFile::NO_ROWS],
            'two name columns' => ["name,full name\nAnn,Ann Lee\n", ListFile::TWO_THE_SAME],
            'a quote never closed' => ["name\nAnn \"Lee\n\"Ben Low\nCam Moe\"\n", ListFile::OPEN_QUOTE],
        ];
    }

    public function test_nothing_chosen_a_list_of_files_and_a_file_php_refused(): void
    {
        $this->post(route('employer.upload.check'))->assertSessionHasErrors(['file' => 'Choose a CSV file first.']);
        $this->post(route('employer.upload.check'), ['file' => 'name'])->assertSessionHasErrors('file');
        $this->post(route('employer.upload.check'), ['file' => [UploadedFile::fake()->create('a.csv')]])->assertSessionHasErrors('file');
        $tooBig = new UploadedFile(__FILE__, 'big.csv', 'text/csv', UPLOAD_ERR_INI_SIZE, true);
        $this->post(route('employer.upload.check'), ['file' => $tooBig])->assertSessionHasErrors(['file' => ListFile::TOO_BIG]);
    }

    public function test_the_kinds_of_csv_that_spreadsheets_write_are_all_read(): void
    {
        $same = [['row' => 2, 'name' => 'Ann Lee', 'email' => 'ann@inbox.test', 'group' => 'Managers'], ['row' => 4, 'name' => 'Ben, Jr. Low', 'email' => '', 'group' => '']];
        foreach ([
            "name,work email,group\nAnn Lee,ann@inbox.test,Managers\n,,\n\"Ben, Jr. Low\",,\n",
            "\xEF\xBB\xBFFull Name;E-mail;Group Name\r\nAnn Lee;ann@inbox.test;Managers\r\n;;\r\n\"Ben, Jr. Low\";;\r\n",
            "EMPLOYEE_NAME,Email Address,group\rAnn Lee , ann@inbox.test,\u{A0}Managers\r\r\"Ben, Jr. Low\"\r",
        ] as $text) {
            $this->assertSame(['rows' => $same, 'not_read' => 0], ListFile::read($text));
        }
    }

    // ---- Strange characters

    public function test_strange_characters_are_refused_and_real_names_are_not(): void
    {
        $bad = ["Ann\u{200B}Lee", "\u{202E}eeL nnA", "Ann\u{0007} Lee", "Ann\u{2028}Lee", "\"Ann\nLee\"", 'Ann <b>Lee</b>', 'Ann 🎉', '12345', 'A', str_repeat('A', 81), "Ann\u{FEFF}"];
        $good = ['José Núñez', "Siobhán O'Brien-Katz", 'Nguyễn Thị Ánh', 'Łukasz Żółć', '李小龍', 'Οδυσσέας Ελύτης', 'مريم حسن', 'D’Angelo Smith Jr.', 'Zoë (Zo) Quist'];
        $rows = array_values($this->rows("name\n".implode("\n", [...$bad, ...$good])."\n"));

        foreach ($rows as $i => [$status, $why]) {
            $this->assertSame($i < count($bad) ? ListUpload::ERROR : ListUpload::READY, $status, [...$bad, ...$good][$i].': '.$why);
        }
        $this->add("name\n".implode("\n", $good), range(2, 10))->assertSessionHas('status');
        $this->assertSame($good, $this->names(), 'Saved letter for letter');
        // The same name with its accents written the other way (as a Mac does) is the same name.
        $this->assertSame(ListUpload::LOOK, $this->rows("name\nJose\u{301} Nu\u{301}n\u{303}ez\n")[2][0]);
    }

    public function test_a_bad_email_or_an_unknown_group_is_a_problem_in_its_own_row(): void
    {
        app(EmployeeGroups::class)->add($this->employer, 'Managers', 20000, $this->hr);
        $gone = app(EmployeeGroups::class)->add($this->employer, 'Interns', 5000, $this->hr);
        app(EmployeeGroups::class)->archive($gone, $this->hr);
        $other = Employer::create(['name' => 'Other Employer', 'monthly_allowance_cents' => 100, 'staff_count' => 1, 'district_id' => $this->employer->district_id]);
        EmployeeGroup::create(['employer_id' => $other->id, 'name' => 'Theirs', 'monthly_cents' => 100]);

        $rows = $this->rows("name,email,group\nAnn Lee,not-an-email,\nBen Low,\"ben@inbox.test, cam@inbox.test\",\nCam Moe,cam@sandbox.invalid,\nDee Noe,,Interns\nEli Orr,,Theirs\nFay Poe,,managers\nGil Roy,<gil@inbox.test>,\n");
        $this->assertSame([ListUpload::ERROR, ListUpload::ERROR, ListUpload::ERROR, ListUpload::ERROR, ListUpload::ERROR, ListUpload::READY, ListUpload::ERROR], array_column($rows, 0));
        $this->assertSame(Invitations::LIVE_SANDBOX_EMAIL, $rows[4][1]);
        $this->assertSame($rows[5][1], $rows[6][1], 'Another employer\'s group is just unknown');

        $this->add("name,group\nFay Poe,managers\n", [2])->assertSessionHas('status');
        $this->assertSame(20000, Employee::firstWhere('display_name', 'Fay Poe')->monthlyCents());
    }

    // ---- The same person twice

    public function test_the_same_person_under_different_spellings_is_shown_and_not_ticked(): void
    {
        $first = Employee::create(['employer_id' => $this->employer->id, 'display_name' => 'Morgan Whitfield']);
        $left = Employee::create(['employer_id' => $this->employer->id, 'display_name' => 'Terry Oduya']);
        app(EmployeeLeaving::class)->left($left, $this->hr);

        $spellings = ['José Núñez', 'Jose Nunez', '"Nunez, Jose"', 'JOSE A. NUNEZ', 'Jose Nunes', 'jose  núñez', 'Morgan Whitfeild', 'terry oduya', 'Josephine Nuñez', 'Joan Nune'];
        $rows = $this->rows("name\n".implode("\n", $spellings)."\n");
        $this->assertSame([ListUpload::READY, null], $rows[2]);
        foreach (range(3, 7) as $n) {
            $this->assertSame([ListUpload::LOOK, 'Looks like row 2. Tick only if this is someone else.'], $rows[$n], $spellings[$n - 2]);
        }
        $this->assertSame([ListUpload::LOOK, "Looks like {$first->publicLabel()}, who is on your list. Tick only if this is someone else."], $rows[8]);
        $this->assertStringContainsString("Looks like {$left->publicLabel()}, who left.", $rows[9][1]);
        $this->assertSame(ListUpload::READY, $rows[10][0], 'Josephine is someone else');

        $page = $this->upload("name\nJosé Núñez\nJose Nunez\n")->getContent();
        $this->assertSame(1, preg_match_all('/name="rows\[\]"[^>]* checked/', $page));
        // Two people can share a name: HR may tick both.
        $this->add("name\nJosé Núñez\nJose Nunez\n", [2, 3])->assertSessionHas('status');
        $this->assertCount(4, $this->names());
        $this->assertFalse(NameMatch::close(NameMatch::key('Ann Lee'), NameMatch::key('Amy Lee')), 'Short names must match exactly');
    }

    public function test_the_same_email_is_found_without_telling_hr_who_has_an_account(): void
    {
        // Someone with an account somewhere, which this employer never typed: nothing is said.
        User::factory()->create(['email' => 'has.account@inbox.test']);
        $this->assertSame(ListUpload::READY, $this->rows("name,email\nAnn Lee,has.account@inbox.test\n")[2][0]);

        $ben = Employee::create(['employer_id' => $this->employer->id, 'display_name' => 'Ben Low']);
        app(Invitations::class)->create($this->hr, $this->employer, Role::Employee, 'ben@inbox.test', $ben);
        $rows = $this->rows("name,email\nCam Moe,BEN@inbox.test\nDee Noe,dee@inbox.test\nEli Orr,Dee@Inbox.test\n");
        $this->assertSame([ListUpload::ERROR, 'You already added or invited someone with this email.'], $rows[2]);
        $this->assertSame([ListUpload::ERROR, 'The same email as row 3.'], $rows[4]);

        // Another employer's invites and lists aren't ours to know.
        $other = Employer::create(['name' => 'Other Employer', 'monthly_allowance_cents' => 100, 'staff_count' => 1, 'district_id' => $this->employer->district_id]);
        Employee::forceCreate(['employer_id' => $other->id, 'display_name' => 'Fay Poe', 'invite_email' => 'fay@inbox.test']);
        $this->assertSame([ListUpload::READY, null], $this->rows("name,email\nFay Poe,fay@inbox.test\n")[2]);
    }

    // ---- What is kept

    public function test_checking_saves_nothing_anywhere_and_other_columns_are_dropped(): void
    {
        $writes = [];
        DB::listen(function ($q) use (&$writes) {
            if (preg_match('/^(insert|update|delete)/i', $q->sql) && ! preg_match('/sessions|last_seen_at/', $q->sql)) {
                $writes[] = $q->sql;
            }
        });
        $page = $this->upload("name,work email,Birthday,Salary\nWilhelmina Quartz,wq@inbox.test,1990-02-03,98765\n")->assertOk()
            ->assertSee('2 other columns were')->assertSee('Row 2: W.Q.')->getContent();
        $this->assertSame([], $writes);
        foreach (['Quartz', 'wq@inbox.test', '1990-02-03', '98765'] as $private) {
            $this->assertStringNotContainsString($private, $page);
            $this->assertStringNotContainsString($private, json_encode(session()->all()));
        }
        $sealed = self::formIn($page, route('employer.upload.store'))['list'];
        $this->assertStringNotContainsString('98765', decrypt($sealed, false), 'Not even in the encrypted field');
    }

    public function test_the_checked_list_works_only_for_that_person_employer_and_half_hour(): void
    {
        $form = self::formIn($this->upload("name\nAnn Lee\n")->getContent(), route('employer.upload.store')) + ['rows' => ['2']];
        $send = fn (array $with = []) => $this->post(route('employer.upload.store'), $with + $form);

        $send(['list' => 'made up'])->assertSessionHas('error', ListUpload::OLD);
        $send(['list' => encrypt(['rows' => []])])->assertSessionHas('error', ListUpload::OLD);
        $send(['list' => ['x']])->assertSessionHas('error', ListUpload::OLD);
        $send(['rows' => []])->assertSessionHas('error', ListUpload::NOBODY);
        $send(['rows' => 'all'])->assertSessionHas('error', ListUpload::NOBODY);
        $this->assertArrayNotHasKey('list', session()->getOldInput());

        $colleague = User::factory()->role(Role::EmployerAdmin)->withoutMembership()->create();
        OrganizationMembership::ensure($colleague, Role::EmployerAdmin, $this->employer);
        $theirs = self::formIn($this->actingAs($colleague)->post(route('employer.upload.check'), ['file' => UploadedFile::fake()->createWithContent('a.csv', "name\nBen Low\n")])->getContent(), route('employer.upload.store'));
        $this->post(route('employer.upload.store'), ['list' => $form['list'], 'rows' => ['2']] + $theirs)->assertSessionHas('error', ListUpload::OLD);

        $this->actingAs($this->hr);
        $form = self::formIn($this->upload("name\nAnn Lee\n")->getContent(), route('employer.upload.store')) + ['rows' => ['2']];
        $this->travel(ListUpload::MINUTES + 1)->minutes();
        $send()->assertSessionHas('error', ListUpload::OLD);
        $this->assertSame([], $this->names());
    }

    public function test_everything_is_checked_again_when_adding(): void
    {
        $form = self::formIn($this->upload("name,email\nAnn Lee,ann@inbox.test\nBen Low,\n")->getContent(), route('employer.upload.store'));
        Employee::create(['employer_id' => $this->employer->id, 'display_name' => 'Anne Lee']);
        Employee::create(['employer_id' => $this->employer->id, 'display_name' => 'Ben Low']);
        $this->post(route('employer.upload.store'), ['rows' => ['2', '3']] + $form)->assertSessionHas('error', ListUpload::CHANGED);
        $this->assertCount(2, $this->names(), 'Nobody was added, not even the unchanged row');
    }

    // ---- Invites

    public function test_invites_go_out_25_at_a_press_and_the_address_is_then_gone(): void
    {
        $people = implode("\n", array_map(fn ($i) => 'Person '.str_repeat(chr(65 + intdiv($i, 26)), 4).str_repeat(chr(65 + $i % 26), 4).",p{$i}@inbox.test", range(0, 29)));
        $this->add("name,email\n{$people}\nNoah Mail,\n", range(2, 32))->assertSessionHas('status');
        Mail::assertNothingSent();
        $this->assertSame([30, 0], [Employee::whereNotNull('invite_email')->count(), Invitation::count()], 'Adding invites nobody');

        $this->get(route('employer.upload'))->assertOk()->assertSee('30 people you added from a file have')->assertSee('Send the next 25');
        $this->post(route('employer.upload.invites'))->assertSessionHas('status', '25 invites were sent.');
        $this->assertSame([5, 25], [Employee::whereNotNull('invite_email')->count(), Invitation::count()]);
        $this->post(route('employer.upload.invites'))->assertSessionHas('status', '5 invites were sent.');
        $this->post(route('employer.upload.invites'))->assertSessionHas('status', 'Nobody is waiting for an invite.');
        Mail::assertSent(InviteEmail::class, 30);
        $this->assertSame(30, Invitation::distinct()->count('email'));
    }

    public function test_an_address_is_cleared_by_an_invite_leaving_or_30_days(): void
    {
        $this->add("name,email\nAnn Lee,ann@inbox.test\nBen Low,ben@inbox.test\nCam Moe,cam@inbox.test\n", [2, 3, 4]);
        [$ann, $ben, $cam] = Employee::orderBy('id')->get()->all();
        app(Invitations::class)->create($this->hr, $this->employer, Role::Employee, 'other@inbox.test', $ann);
        app(EmployeeLeaving::class)->left($ben, $this->hr);
        $this->assertSame([null, null, 'cam@inbox.test'], Employee::orderBy('id')->pluck('invite_email')->all());

        $this->travel(29)->days();
        $this->artisan('invite-emails:purge')->expectsOutputToContain('Deleted 0 unused invite address(es)');
        $this->travel(2)->days();
        $this->artisan('invite-emails:purge', ['--dry-run' => true])->expectsOutputToContain('Would delete 1 unused invite address(es)');
        $this->assertNotNull($cam->fresh()->invite_email);
        $this->artisan('invite-emails:purge')->expectsOutputToContain('Deleted 1 unused invite address(es)');
        $this->assertNull($cam->fresh()->invite_email);
    }

    public function test_with_email_off_no_address_is_kept_and_no_invite_is_sent(): void
    {
        $this->emailOff();
        $this->add("name,email\nAnn Lee,ann@inbox.test\n", [2])->assertSessionHas('status', 'Added 1 person to the roster. Nobody was invited or given credits yet.');
        $this->assertSame([null], Employee::pluck('invite_email')->all());
        $this->assertFalse(ListInvites::on());
        $this->get(route('employer.upload'))->assertSee('the work emails are checked but not kept');
        $this->post(route('employer.upload.invites'))->assertSessionHas('error');
        $this->assertSame(0, Invitation::count());
    }

    public function test_judges_look_and_the_sample_file_is_good(): void
    {
        $sample = $this->get(route('employer.upload.sample'))->assertOk()->assertDownload('employee-list-sample.csv')->streamedContent();
        $this->assertSame([ListUpload::READY, ListUpload::READY, ListUpload::READY], array_column($this->rows($sample), 0));
        $this->assertSame([], $this->names());
    }

    /** On live the shared demo login may look at this page and take the sample file. It adds nobody. */
    public function test_the_shared_demo_login_looks_and_changes_nothing(): void
    {
        config(['demo.accounts.employer_admin.email' => $this->hr->email]);
        $people = Employee::count();
        $this->actingAs($this->hr)->get(route('employer.upload'))->assertOk()->assertSee('Download a sample file')->assertDontSee('Check the file');
        $this->get(route('employer.upload.sample'))->assertOk();
        $this->post(route('employer.upload.check'), ['file' => UploadedFile::fake()->createWithContent('people.csv', "name\nAlex Sample\n")])->assertForbidden();
        $this->post(route('employer.upload.store'), ['list' => 'x', 'rows' => ['2']])->assertForbidden();
        $this->post(route('employer.upload.invites'))->assertForbidden();
        $this->assertSame($people, Employee::count());
    }
}
