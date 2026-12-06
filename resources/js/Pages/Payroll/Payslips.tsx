import { Head, Link } from '@inertiajs/react';
import AppLayout from '@/Layouts/AppLayout';
import { Card, Money, Pagination, StatusBadge, Title } from '@/Components/UI';
import { PageList } from '@/types';
import '../../../css/business-workflows.css';

type Slip = { id: number; net_minor: number; run: { period_start: string; period_end: string; status: string } };

export default function Payslips({ slips }: { slips: PageList<Slip> }) {
  return <AppLayout>
    <Head title="My payslips" />
    <Title title="My payslips" actions={<Link href="/profile" className="btn btn-secondary">Profile</Link>} />
    <Card title="Payroll statements">
      {!slips.data.length && <p>No payslips are available for this account.</p>}
      {slips.data.map(slip => <section className="workflow-row" key={slip.id}>
        <div className="workflow-actions"><strong>{slip.run.period_start} to {slip.run.period_end}</strong><StatusBadge value={slip.run.status} /></div>
        <p>Net pay accrued <Money amount={slip.net_minor} currency="NGN" /></p>
        <a className="btn btn-secondary" href={`/payslips/${slip.id}/pdf`}>Download payslip</a>
      </section>)}
      <Pagination p={slips} />
    </Card>
  </AppLayout>;
}
