<div class="grid gap-4 sm:grid-cols-2 2xl:grid-cols-4">
    <x-dashboard.stat label="Total deliveries" icon="distribution" metric="total" description="Across your selected domains" />
    <x-dashboard.stat label="Successful deliveries" icon="check" metric="successful" description="Links delivered successfully" />
    <x-dashboard.stat label="Failed deliveries" icon="circle-alert" metric="failed" description="Completed attempts with errors" />
    <x-dashboard.stat label="Success rate" icon="reports" metric="rate" description="Of all completed attempts" />
</div>
