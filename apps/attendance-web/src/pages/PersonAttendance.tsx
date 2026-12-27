import { ArrowLeft } from 'lucide-react';
import { Link, useParams, useSearchParams } from 'react-router-dom';
import PersonPerformance from '../components/PersonPerformance';

/** One person's attendance, for HR, administrators and supervisors (within scope). */
export default function PersonAttendance() {
  const { employeeId = '' } = useParams();
  const [query] = useSearchParams();
  return (
    <>
      <p>
        <Link className="button secondary" to="/reports"><ArrowLeft size={16} aria-hidden />Back to reports</Link>
      </p>
      <PersonPerformance key={employeeId} path={`/people/${encodeURIComponent(employeeId)}/performance`} from={query.get('from')} to={query.get('to')} />
    </>
  );
}
