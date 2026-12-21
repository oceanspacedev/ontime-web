import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { act, type ReactElement } from 'react';
import { Alert } from 'react-native';
import { createRoot } from 'test-renderer';

import HistoryScreen from '@/app/(app)/history';
import ApprovalScreen from '@/app/approval/[type]/[id]';
import LeaveCalendarScreen from '@/app/calendar';
import NewLeaveScreen from '@/app/request/leave/new';
import { currentMonth, monthRange } from '@/components/MonthSwitcher';
import * as api from '@/lib/api/client';
import { attendanceReport, leaveCalendar } from '@/lib/api/reports';
import { queryKeys } from '@/lib/queryClient';

jest.mock('@/lib/session', () => ({
  useSession: () => ({ roles: ['Freelancer'], permissions: ['Create:LeaveRequest'], freelancer: { full_name: 'Sari' } }),
}));
jest.mock('@expo/vector-icons', () => ({ Ionicons: () => null }));
jest.mock('expo-router', () => ({ useLocalSearchParams: () => ({ type: 'leave', id: '12' }) }));
jest.mock('react-native-safe-area-context', () => ({ useSafeAreaInsets: () => ({ top: 0, bottom: 0 }) }));
jest.mock('@/components/DateTimeField', () => ({
  DateTimeField: ({ label, onChange }: { label: string; onChange: (date: string) => void }) => {
    const { TextInput } = jest.requireActual<typeof import('react-native')>('react-native');
    return <TextInput accessibilityLabel={label} onChangeText={onChange} />;
  },
}));

let client: QueryClient;
let root: ReturnType<typeof createRoot>;

beforeEach(() => {
  client = new QueryClient({ defaultOptions: { queries: { staleTime: Infinity }, mutations: { gcTime: 0 } } });
  root = createRoot();
  jest.spyOn(Alert, 'alert').mockImplementation(() => {});
});

afterEach(async () => {
  await act(async () => root.unmount());
  client.clear();
  jest.restoreAllMocks();
});

async function render(screen: ReactElement) {
  await act(async () => {
    root.render(<QueryClientProvider client={client}>{screen}</QueryClientProvider>);
  });
}

function button(label: string) {
  return root.container.queryAll(
    (node) => node.props.accessibilityRole === 'button' && node.queryAll((child) => child.children.includes(label)).length > 0,
  )[0];
}

it.each([
  ['Izin', 'permission'],
  ['Libur', 'day_off'],
])('lets a freelancer submit %s for a single date without annual leave', async (label, type) => {
  const { month, year } = currentMonth();
  const date = monthRange({ month, year }).start;
  const calendar = queryKeys.calendar(month, year);
  client.setQueryData(calendar, { data: [] });
  const request = jest.spyOn(api, 'request').mockResolvedValueOnce({ message: 'Pengajuan diterima' });

  await render(<NewLeaveScreen />);
  expect(button('Cuti Tahunan')).toBeUndefined();
  expect(button(label)).toBeDefined();
  await act(async () => {
    button(label).props.onClick();
    root.container.queryAll((node) => node.props.accessibilityLabel === 'Tanggal mulai')[0].props.onChangeText(date);
    root.container.queryAll((node) => node.props.multiline)[0].props.onChangeText('Acara keluarga');
  });
  await act(async () => {
    button('Kirim pengajuan').props.onClick();
  });
  expect(request).toHaveBeenCalledWith('/leave-requests', expect.objectContaining({ method: 'POST' }));
  const form = request.mock.calls[0][1]?.form;
  expect(form?.getAll('leave_type')).toEqual([type]);
  expect(form?.getAll('start_date')).toEqual([date]);
  expect(form?.getAll('end_date')).toEqual([date]);
  expect(form?.getAll('reason')).toEqual(['Acara keluarga']);

  request.mockResolvedValueOnce({
    data: [{ id: 12, person_name: 'Sari', leave_type: type, status: 'pending', start_date: date, end_date: date, days_count: 1 }],
  });
  await client.fetchQuery({ queryKey: calendar, queryFn: () => leaveCalendar(month, year) });
  await render(<LeaveCalendarScreen />);
  expect(root.container.queryAll((node) => node.children.includes(label))).toHaveLength(1);
});

it('shows Libur to the approver and refreshes the attendance summary after approval', async () => {
  const pending = {
    id: 12, leave_type: 'day_off', leave_type_label: 'Libur', status: 'pending', current_step: 1, total_steps: 1,
    start_date: '2027-01-12', end_date: '2027-01-12', days_count: 1, reason: 'Acara keluarga', created_at: '2027-01-04T09:00:00Z',
  };
  const report = queryKeys.report('2027-01-01', '2027-01-31');
  client.setQueryData(report, { summary: { total_off: 0 } });
  client.setQueryData(queryKeys.requestDetail('leave', 12), { kind: 'leave', data: pending });
  const request = jest.spyOn(api, 'request')
    .mockResolvedValueOnce({ message: 'Disetujui', status: 'approved' })
    .mockResolvedValue({ data: { ...pending, status: 'approved' } });

  await render(<ApprovalScreen />);
  expect(root.container.queryAll((node) => node.children.includes('Libur'))).toHaveLength(1);
  await act(async () => {
    button('Setujui').props.onClick();
    const actions = jest.mocked(Alert.alert).mock.calls[0][2];
    actions?.find((action) => action.text === 'Setujui')?.onPress?.();
  });

  expect(request).toHaveBeenCalledWith('/approvals/leave/12/process', expect.objectContaining({
    method: 'PUT', json: expect.objectContaining({ action: 'approved', current_step: 1 }),
  }));
  request.mockResolvedValueOnce({ summary: { total_off: 1 } });
  const latest = await client.fetchQuery({ queryKey: report, queryFn: () => attendanceReport('2027-01-01', '2027-01-31') });
  expect(latest.summary).toMatchObject({ total_off: 1 });
});

it.each([
  { off: 2, value: '2 hari' },
  { off: 0, value: '0 hari' },
  { off: undefined, value: null },
])('shows a separate Libur count in Riwayat when the server provides $off', async ({ off, value }) => {
  const month = currentMonth();
  const range = monthRange(month);
  client.setQueryData(queryKeys.report(range.start, range.end), {
    summary: { total_present: 10, total_late: 0, total_leave: 1, total_absent: 3, total_off: off },
  });
  client.setQueryData(queryKeys.attendances({ ...month }), {
    pages: [{ data: [], pagination: { current_page: 1, last_page: 1 } }],
    pageParams: [1],
  });

  await render(<HistoryScreen />);
  const labels = root.container.queryAll((node) => node.children.includes('Libur'));
  expect(labels).toHaveLength(value === null ? 0 : 1);
  if (value !== null) {
    expect(root.container.queryAll((node) => node.children.join('') === value)).toHaveLength(1);
  }
});
