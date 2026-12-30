<?php

namespace KimaiPlugin\FrontendAuthBundle\Command;

use Doctrine\DBAL\Connection;
use KimaiPlugin\FrontendAuthBundle\Service\TeamsDailyReport;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'kimai:bundle:teams:daily-report', description: 'Post the previous Darwin day work report to Teams')]
final class TeamsDailyReportCommand extends Command
{
    public function __construct(private readonly TeamsDailyReport $report, private readonly Connection $db)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('preview', null, InputOption::VALUE_NONE, 'Print a report without sending or recording it');
        $this->addOption('date', null, InputOption::VALUE_REQUIRED, 'Report date in Australia/Darwin (YYYY-MM-DD); preview only');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $zone = new \DateTimeZone('Australia/Darwin');
        $date = $input->getOption('date');
        $preview = (bool) $input->getOption('preview');
        if ($date !== null && (!$preview || !\is_string($date) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date))) {
            $output->writeln('<error>Use --date=YYYY-MM-DD with --preview.</error>');
            return Command::INVALID;
        }
        $day = $date === null ? (new \DateTimeImmutable('today', $zone))->modify('-1 day') : \DateTimeImmutable::createFromFormat('!Y-m-d', $date, $zone);
        if ($day === false || ($date !== null && $day->format('Y-m-d') !== $date)) {
            $output->writeln('<error>Invalid report date.</error>');
            return Command::INVALID;
        }
        if ($preview) {
            $output->writeln(json_encode($this->report->card($day, $this->report->build($day)), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
            return Command::SUCCESS;
        }
        $url = getenv('TEAMS_WORKFLOW_URL');
        if (!\is_string($url) || $url === '') {
            return Command::SUCCESS;
        }
        $locked = (int) $this->db->fetchOne('SELECT GET_LOCK(?, 0)', ['kimai_teams_daily_report']);
        if ($locked !== 1) {
            return Command::FAILURE;
        }
        try {
            $this->db->executeStatement('CREATE TABLE IF NOT EXISTS kimai2_teams_daily_report (report_date DATE NOT NULL PRIMARY KEY, sent_at DATETIME NOT NULL)');
            $key = $day->format('Y-m-d');
            if ($this->db->fetchOne('SELECT report_date FROM kimai2_teams_daily_report WHERE report_date = ?', [$key]) !== false) {
                return Command::SUCCESS;
            }
            $card = $this->report->card($day, $this->report->build($day));
            if (strlen(json_encode($card, JSON_THROW_ON_ERROR)) > 27000) {
                throw new \RuntimeException('Teams report exceeds the message size limit.');
            }
            $this->report->send($url, $card);
            $this->db->insert('kimai2_teams_daily_report', ['report_date' => $key, 'sent_at' => gmdate('Y-m-d H:i:s')]);
            $output->writeln('<info>Teams daily report sent for ' . $key . '.</info>');
            return Command::SUCCESS;
        } catch (\Throwable $e) {
            $output->writeln('<error>Teams daily report failed: ' . $e->getMessage() . '</error>');
            return Command::FAILURE;
        } finally {
            $this->db->fetchOne('SELECT RELEASE_LOCK(?)', ['kimai_teams_daily_report']);
        }
    }
}
