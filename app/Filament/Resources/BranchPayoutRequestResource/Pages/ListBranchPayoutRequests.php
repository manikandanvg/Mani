<?php

namespace App\Filament\Resources\BranchPayoutRequestResource\Pages;

use App\Filament\Resources\BranchPayoutRequestResource;
use App\Filament\Resources\WalletWithdrawalResource;
use App\Models\BranchPayoutRequest;
use Filament\Actions;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Border;
use OpenSpout\Common\Entity\Style\BorderPart;
use OpenSpout\Common\Entity\Style\Color;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Writer as XlsxWriter;

class ListBranchPayoutRequests extends ListRecords
{
    protected static string $resource = BranchPayoutRequestResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\ActionGroup::make([
                Actions\Action::make('bankReportSbi')
                    ->label('SBI AC')
                    ->icon('heroicon-o-arrow-down-tray')
                    ->visible(fn () => WalletWithdrawalResource::isHq())
                    ->action(fn () => $this->bankReport(true)),
                Actions\Action::make('bankReportOther')
                    ->label('OTHER AC')
                    ->icon('heroicon-o-arrow-down-tray')
                    ->visible(fn () => WalletWithdrawalResource::isHq())
                    ->action(fn () => $this->bankReport(false)),
            ])
                ->label('BANK REPORT')
                ->icon('heroicon-o-arrow-down-tray')
                ->color('success')
                ->button(),
        ];
    }

    /**
     * User 2027-01-02: the sheet HQ keys into the bank — one line per branch (its several
     * requests added up), largest amount first, in the layout of the hand-made "OTHER BANK" /
     * "SBI ACCOUNT" workbooks. It takes the requests the table lists (filters and search apply).
     * Two downloads: the SBI accounts (IFSC starting SBIN) and every other bank.
     */
    protected function bankReport(bool $sbiOnly)
    {
        $requests = $this->getFilteredTableQuery()->reorder()
            ->with(['branch.distributorUser.memberAccount'])
            ->get();

        if ($requests->isEmpty()) {
            Notification::make()->warning()->title(__('No requests in the list'))->send();

            return null;
        }

        $lines = $requests->groupBy('branch_id')
            ->map(function ($group) {
                /** @var BranchPayoutRequest $first */
                $first = $group->first();
                $branch = $first->branch;
                $own = filled($branch?->bank_acno);            // the branch's own bank first, the dealer's as fallback
                $dealer = $own ? null : $first->dealerBank();

                $clean = fn ($v) => trim(preg_replace('/\s+/', ' ', (string) $v));
                $name = $clean($branch?->name);
                $holder = $clean($own ? $branch->bank_holder : $dealer?->name);
                $ifsc = strtoupper($clean($own ? $branch->bank_ifsc : $dealer?->ifsc));

                return [
                    // holder + branch name; the holder alone when it already carries the branch name
                    'customer' => mb_strtoupper(match (true) {
                        $holder === '' => $name,
                        $name === '' || mb_stripos($holder, $name) !== false => $holder,
                        default => $holder . ' - ' . $name,
                    }),
                    'location' => mb_strtoupper($clean($branch?->city)),
                    'acno' => $clean($own ? $branch->bank_acno : $dealer?->bank_acno),
                    'bank' => mb_strtoupper($clean($own ? $branch->bank_name : $dealer?->bank_name)),
                    'ifsc' => $ifsc,
                    'amount' => round((float) $group->sum('amount'), 2),
                ];
            })
            ->sortByDesc('amount')
            ->values();

        $rows = $lines->filter(fn ($l) => str_starts_with($l['ifsc'], 'SBIN') === $sbiOnly)->values();
        $title = $sbiOnly ? 'SBI AC' : 'OTHER AC';

        if ($rows->isEmpty()) {
            Notification::make()->warning()->title(__('No :t lines in the list', ['t' => $title]))->send();

            return null;
        }

        $border = new Border(
            new BorderPart(Border::LEFT, Color::BLACK, Border::WIDTH_THIN),
            new BorderPart(Border::RIGHT, Color::BLACK, Border::WIDTH_THIN),
            new BorderPart(Border::TOP, Color::BLACK, Border::WIDTH_THIN),
            new BorderPart(Border::BOTTOM, Color::BLACK, Border::WIDTH_THIN),
        );
        $cell = (new Style)->setBorder($border);
        $head = (new Style)->setBorder($border)->setFontBold();
        $money = (new Style)->setBorder($border)->setFormat('0.00');
        $total = (new Style)->setBorder($border)->setFontBold()->setFontSize(12);
        $totalMoney = (new Style)->setBorder($border)->setFontBold()->setFontSize(12)->setFormat('0.00');

        $tmp = tempnam(sys_get_temp_dir(), 'xlsx');
        $writer = new XlsxWriter;
        $writer->openToFile($tmp);

        {
            $sheet = $writer->getCurrentSheet();
            $sheet->setName($title);
            foreach ([34, 24, 22, 28, 16, 17, 25] as $col => $width) {
                $sheet->setColumnWidth($width, $col + 1);
            }

            $writer->addRow(Row::fromValues(['CUSTOMER', 'LOCATION', 'ACCOUNT NUMBER', 'BANK NAME', 'IFSC CODE', 'PAYABLE', 'REMARKS'], $head));
            foreach ($rows as $l) {
                $writer->addRow(new Row([
                    Cell::fromValue($l['customer'], $cell),
                    Cell::fromValue($l['location'], $cell),
                    Cell::fromValue($l['acno'], $cell),          // text — a long account number keeps every digit
                    Cell::fromValue($l['bank'], $cell),
                    Cell::fromValue($l['ifsc'], $cell),
                    Cell::fromValue($l['amount'], $money),
                    Cell::fromValue('PROMOTIONAL INCENTIVE', $cell),
                ]));
            }
            $writer->addRow(new Row([
                Cell::fromValue('', $total), Cell::fromValue('', $total), Cell::fromValue('', $total), Cell::fromValue('', $total),
                Cell::fromValue('Total', $total),
                Cell::fromValue(round((float) $rows->sum('amount'), 2), $totalMoney),
            ]));
        }
        $writer->close();

        return response()->download($tmp, ($sbiOnly ? 'sbi-ac-' : 'other-ac-') . now()->format('d-m-Y-Hi') . '.xlsx')->deleteFileAfterSend();
    }
}
