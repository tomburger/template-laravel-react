import ReactMarkdown from 'react-markdown';

interface MarkdownViewerProps {
  content: string;
}

const MarkdownViewer: React.FC<MarkdownViewerProps> = ({ content }) => (
  <div className="markdown-viewer">
    <ReactMarkdown>{content}</ReactMarkdown>
  </div>
);

export default MarkdownViewer;
