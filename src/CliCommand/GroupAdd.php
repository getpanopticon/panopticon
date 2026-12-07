<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

namespace Akeeba\Panopticon\CliCommand;

defined('AKEEBA') || die;

use Akeeba\Panopticon\CliCommand\Attribute\ConfigAssertion;
use Akeeba\Panopticon\Factory;
use Akeeba\Panopticon\Library\Permissions\SiteRole;
use Akeeba\Panopticon\Model\Groups;
use RuntimeException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
	name: 'group:add',
	description: 'Creates or overwrites a user group',
	hidden: false,
)]
#[ConfigAssertion(true)]
class GroupAdd extends AbstractCommand
{
	protected function interact(InputInterface $input, OutputInterface $output)
	{
		$title = $input->getOption('title');

		if (empty($title))
		{
			$title = $this->ioStyle->ask(
				'Please enter the group title',
				null,
				function ($value) {
					if (empty($value))
					{
						throw new RuntimeException('The group title cannot be empty');
					}

					return $value;
				}
			);

			$input->setOption('title', $title);
		}

		$role = $input->getOption('role');

		if (empty($role))
		{
			$role = $this->ioStyle->choice(
				'Please select the role of this group',
				['none', 'viewer', 'manager'],
				'viewer'
			);

			$input->setOption('role', $role);
		}
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$title      = $input->getOption('title');
		$roleName   = strtolower(trim((string) $input->getOption('role')));
		$allSites   = (bool) $input->getOption('all-sites');
		$siteEmails = $input->getOption('site-emails');
		$overwrite  = (bool)$input->getOption('overwrite');

		$role = SiteRole::tryFrom($roleName);

		if ($role === null)
		{
			$this->ioStyle->error(
				sprintf('Invalid role "%s". Use one of: none, viewer, manager.', $roleName)
			);

			return Command::FAILURE;
		}

		$container = Factory::getContainer();
		/** @var Groups $model */
		$model = $container->mvcFactory->makeTempModel('Groups');

		$model->setState('search', $title);
		$existingGroup = $model->get(true)->filter(fn(Groups $x) => $x->title === $title)->first();

		if (!empty($existingGroup) && !$overwrite)
		{
			$this->ioStyle->error(
				sprintf('Group "%s" already exists.', $title)
			);

			return Command::FAILURE;
		}
		elseif (!empty($existingGroup))
		{
			$this->ioStyle->warning(
				sprintf('Modifying existing group "%s".', $title)
			);
			$group = $existingGroup;
		}
		else
		{
			$this->ioStyle->info(
				sprintf('Creating new group "%s".', $title)
			);
			$group = $container->mvcFactory->makeTempModel('Groups');
		}

		$group->title = $title;
		$group->setRole($role);
		$group->setAppliesToAllSites($allSites);
		$group->setReceivesSiteEmails($siteEmails === null ? null : (bool) $siteEmails);

		try
		{
			$group->save();
		}
		catch (\Exception $e)
		{
			$this->ioStyle->error('Failed to save group: ' . $e->getMessage());

			return Command::FAILURE;
		}

		$this->ioStyle->success(
			sprintf('Successfully saved group "%s".', $title)
		);

		return Command::SUCCESS;
	}

	protected function configure()
	{
		$this
			->addOption('title', 't', InputOption::VALUE_REQUIRED, 'Group title')
			->addOption('role', 'r', InputOption::VALUE_REQUIRED, 'The role of the group on its sites: none, viewer or manager')
			->addOption('all-sites', null, InputOption::VALUE_NEGATABLE, 'Does the group apply to all sites, current and future?', false)
			->addOption('site-emails', null, InputOption::VALUE_NEGATABLE, 'Do the members receive site emails? Default: yes for managers, no otherwise', null)
			->addOption('overwrite', 'o', InputOption::VALUE_NEGATABLE, 'Overwrite an existing group?', false);
	}
}
