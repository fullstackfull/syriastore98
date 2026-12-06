<?php

namespace App\DataTables;

use App\Models\SupportTicket;
use Illuminate\Database\Eloquent\Builder as QueryBuilder;
use Yajra\DataTables\EloquentDataTable;
use Yajra\DataTables\Html\Builder as HtmlBuilder;
use Yajra\DataTables\Html\Button;
use Yajra\DataTables\Html\Column;
use Yajra\DataTables\Html\Editor\Editor;
use Yajra\DataTables\Html\Editor\Fields;
use Yajra\DataTables\Services\DataTable;

class SupportTicketDataTable extends DataTable
{
    /**
     * Build the DataTable class.
     *
     * @param QueryBuilder $query Results from query() method.
     */
    public function dataTable(QueryBuilder $query): EloquentDataTable
    {
        return (new EloquentDataTable($query))
        ->addIndexColumn()
        ->editColumn('ticket_id', function (SupportTicket $ticket) {
            if (auth()->user() && auth()->user()->isAbleTo('Replay Support Ticket')) {
                $url = route('support_ticket.edit', $ticket->id);
                $ticket_number = '<a class="btn btn-outline-primary" href="'.e($url).'">#'.e($ticket->ticket_id).'</a>';
            } else {
                $ticket_number = '-';
            }

            return $ticket_number;
        })
        /*
         * `SUPPORT-001`, 2026-12-06 — THIS COLUMN LINKED TO THE WRONG ORDER, AND IT SHOWED THE
         * RIGHT NUMBER WHILE DOING IT, WHICH IS WHY NOBODY SAW IT.
         *
         * It read `Crypt::encrypt($ticket->id)` — the TICKET's own id — while printing
         * `$ticket->orderData->product_order_id`, which `SupportTicket::orderData()` resolves through
         * `order_id`. So the label named the shopper's order and the href addressed whatever order
         * happens to carry the ticket's id: a different order, another tenant's, or none. What a
         * merchant then saw depended on `OrderDocumentAccessGuard`, which owns row ownership for
         * this URI — a refusal for an order outside their store, and for the collision case (an
         * order of theirs whose id equals the ticket's) the WRONG ORDER rendered as the right one.
         * A support reply written against another shopper's order is the cost.
         *
         * NOT A TENANCY FIX AND NOT CLAIMED AS ONE: the guard already decides who may open an
         * order and is unchanged. This makes the link address the order the row is about.
         *
         * AND A TICKET WITH NO ORDER NOW PRINTS A DASH RATHER THAN A LINK. `support_tickets.order_id`
         * is nullable and a ticket raised from the help desk has none, so the old shape rendered a
         * clickable `#-` pointing at `Crypt::encrypt($ticket->id)` — an invitation to open
         * somebody's order from a row that names none.
         */
        ->editColumn('order_id', function (SupportTicket $ticket) {
            $reference = $ticket->orderData->product_order_id ?? null;

            if ($ticket->order_id === null || trim((string) $ticket->order_id) === '' || $reference === null) {
                return '-';
            }

            $url = route('order.view', \Illuminate\Support\Facades\Crypt::encrypt($ticket->order_id));

            return '<a class="btn btn-outline-primary" href="'.e($url).'">#'.e($reference).'</a>';
        })
        ->editColumn('created_at', function (SupportTicket $ticket) {
            return $ticket->created_at ? $ticket->created_at->format('Y-m-d H:i:s') : '-';
        })
        ->editColumn('customer_id', function (SupportTicket $ticket) {
            // P1-SEC-79: the shopper's name is free text at registration, and `customer_id` is a raw column
            return $ticket->UserData ? e($ticket->UserData->name) : '';
        })
        ->editColumn('status', function (SupportTicket $ticket) {
            return '<span class="badge fix_badges bg-primary p-2 px-3 rounded-1">'.e($ticket->status).'</span>';
        })
        ->addColumn('action', function (SupportTicket $ticket) {
            return view('support.action', compact('ticket'));
        })
        ->filterColumn('customer_id', function ($query, $keyword) {
            $query->whereRaw("CONCAT(customers.first_name, ' ', customers.last_name) LIKE ?", ["%{$keyword}%"]);
        })
        ->filterColumn('order_id', function ($query, $keyword) {
            $query->whereHas("orderData", function ($q) use ($keyword) {
                $q->where("product_order_id", "like", "%{$keyword}%");
            });
        })
        ->rawColumns(['ticket_id', 'order_id', 'created_at', 'customer_id', 'status', 'action']);
    }

    /**
     * Get the query source of dataTable.
     */
    public function query(SupportTicket $model): QueryBuilder
    {
        return $model->newQuery()->leftjoin('customers', 'customers.id', '=', 'support_tickets.customer_id')->where('support_tickets.store_id', getCurrentStore())->select('support_tickets.*', 'customers.first_name', 'customers.last_name'); ;
    }

    /**
     * Optional method if you want to use the html builder.
     */
        public function html(): HtmlBuilder
    {
        return buildDataTable('supportticket-table', $this->builder(), $this->getColumns());
    }

    /**
     * Get the dataTable columns definition.
     */
        public function getColumns(): array
    {
        return buildDataTableColumn([
            'ticket_id' => ['title' => __('Ticket ID')],
            'order_id' => ['title' => __('Order ID')],
            'title' => ['title' => __('Title')],
            'created_at' => ['title' => __('Date')],
            'customer_id' => ['title' => __('User')],
            'status' => ['title' => __('Status'), 'addClass' => 'text-capitalize']
        ]);
    }

    /**
     * Get the filename for export.
     */
    protected function filename(): string
    {
        return 'SupportTicket_' . date('YmdHis');
    }
}
